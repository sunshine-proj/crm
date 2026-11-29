<?php

namespace App\Service\Ecommerce;

use App\Entity\ChannelListing;
use App\Entity\OnlineOrder;
use App\Entity\OnlineOrderEvent;
use App\Entity\Product;
use App\Entity\SalesChannel;
use App\Entity\SalesDocument;
use App\Repository\ChannelListingRepository;
use App\Repository\OnlineOrderRepository;
use App\Repository\ProductRepository;
use App\Service\InvoiceMoney;
use App\Service\Module\ModuleGate;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Online orders: import from a channel (once per external order id), payment, stock allocation, cancellation,
 * delivery and the expiry of unpaid orders' reservations. An imported order becomes an ordinary sales order billed to
 * the channel's client account, so shipping, dispatch and invoicing use the existing sales and inventory flows. A
 * channel without backorders refuses an order its warehouse cannot cover. Stock is reserved on import, or on payment
 * when the module's `reserve_on_payment` setting is on. Every step is written to the order's timeline.
 */
final class OnlineOrderService
{
    private const MAX_LINES = 200;
    private const MAX_QUANTITY = 100_000;
    private const MAX_TOTAL_MINOR = 1_000_000_000_000;

    public function __construct(
        private readonly OnlineOrderRepository $orders,
        private readonly ChannelListingRepository $listings,
        private readonly ProductRepository $products,
        private readonly StockReservations $reservations,
        private readonly InvoiceMoney $money,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /**
     * @param array<string, mixed> $input external_order_id, placed_at, customer {name, email}, shipping_address,
     *                                    lines [{sku|product_id, quantity, unit_price?}], payment {reference}?
     * @return array{order: OnlineOrder, created: bool}
     */
    public function import(SalesChannel $channel, array $input, string $actor): array
    {
        if (!$channel->isActive()) {
            throw new EcommerceRefused('The channel is inactive; activate it before importing its orders.');
        }
        $externalId = is_string($input['external_order_id'] ?? null) ? trim($input['external_order_id']) : '';
        $existing = $externalId === '' ? null : $this->orders->findOneBy(['channel' => $channel, 'externalOrderId' => $externalId]);
        if ($existing !== null) {
            return ['order' => $existing, 'created' => false];
        }
        [$items, $total] = $this->lines($channel, $input['lines'] ?? null);
        $placedAt = $this->moment($input['placed_at'] ?? null);
        $customer = is_array($input['customer'] ?? null) ? $input['customer'] : [];
        $payment = is_array($input['payment'] ?? null) ? $input['payment'] : null;

        try {
            $order = $this->entityManager->wrapInTransaction(function () use ($channel, $externalId, $items, $total, $placedAt, $customer, $input, $payment, $actor): OnlineOrder {
                $salesOrder = new SalesDocument('sales_order', $channel->getClient(), $channel->getCurrency(), $items, $total);
                $order = EcommerceRefused::guard(static fn (): OnlineOrder => new OnlineOrder($channel, $externalId, $salesOrder, (string) ($customer['name'] ?? ''), (string) ($customer['email'] ?? ''), is_string($input['shipping_address'] ?? null) ? $input['shipping_address'] : '', $placedAt));
                $this->entityManager->persist($salesOrder);
                $this->entityManager->persist($order);
                $this->entityManager->flush();
                $salesOrder->setDocumentNumber(sprintf('SO-%s-%06d', (new \DateTimeImmutable())->format('Y'), $salesOrder->getId()));
                $this->event($order, 'imported', sprintf('Order %s imported from %s: %d line(s), %s %s.', $externalId, $channel->getName(), count($items), $this->money->formatMinor($total), $channel->getCurrency()), $actor);
                $hold = $payment !== null || !$this->reservesOnPayment();
                $this->allocateInside($order, $actor, $hold, !$channel->allowsBackorders());
                if ($payment !== null) {
                    $this->payInside($order, $payment['reference'] ?? null, $payment['paid_at'] ?? null, $actor, false);
                }
                $this->entityManager->flush();

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            throw new EcommerceRefused('This order was imported at the same moment by another request; import it again to get it.');
        }
        $this->auditLogger->info('Online order imported.', ['online_order_id' => $order->getId(), 'channel' => $channel->getCode(), 'external_order_id' => $externalId, 'actor' => $actor]);

        return ['order' => $order, 'created' => true];
    }

    /** Records the payment and reserves what the order still needs (stock held back until payment, or let go). */
    public function markPaid(OnlineOrder $order, mixed $reference, mixed $paidAt, string $actor): OnlineOrder
    {
        $this->entityManager->wrapInTransaction(function () use ($order, $reference, $paidAt, $actor): void {
            $this->lockOrder($order);
            $this->payInside($order, $reference, $paidAt, $actor, true);
            $this->entityManager->flush();
        });

        return $order;
    }

    public function markDelivered(OnlineOrder $order, mixed $deliveredAt, string $actor): OnlineOrder
    {
        $this->entityManager->wrapInTransaction(function () use ($order, $deliveredAt, $actor): void {
            $this->lockOrder($order);
            $moment = $deliveredAt === null || $deliveredAt === '' ? new \DateTimeImmutable() : $this->moment($deliveredAt);
            EcommerceRefused::guard(static fn (): OnlineOrder => $order->markDelivered($moment));
            $this->event($order, 'delivered', 'Delivered on '.$moment->format('Y-m-d H:i').'.', $actor);
            $this->entityManager->flush();
        });

        return $order;
    }

    /**
     * Lets the reservations of orders still unpaid after the module's `unpaid_reservation_hours` lapse, so their stock
     * can be sold again; paying such an order reserves again. Safe to run repeatedly.
     *
     * @return int orders whose stock was let go
     */
    public function expireUnpaidReservations(\DateTimeImmutable $now, string $actor = 'scheduled job'): int
    {
        if (!$this->modules->isEnabled('ecommerce')) {
            return 0;
        }
        $hours = (int) $this->modules->setting('ecommerce', 'unpaid_reservation_hours');
        if ($hours < 1) {
            return 0;
        }

        return $this->entityManager->wrapInTransaction(function () use ($now, $hours, $actor): int {
            $count = 0;
            foreach ($this->reservations->expireUnpaid($now->modify(sprintf('-%d hours', $hours))) as ['order' => $order, 'reservations' => $lapsed]) {
                $quantities = [];
                foreach ($lapsed as $reservation) {
                    $quantities[(int) $reservation->getProduct()->getId()] = ($quantities[(int) $reservation->getProduct()->getId()] ?? 0) + $reservation->getQuantity();
                }
                $this->event($order, 'reservation_expired', sprintf('Unpaid after %d hours: released %s. Stock is reserved again when the order is paid.', $hours, $this->describe($quantities)), $actor);
                ++$count;
            }
            $this->entityManager->flush();

            return $count;
        });
    }

    /** Reserves stock that has arrived since the order was imported. */
    public function allocate(OnlineOrder $order, string $actor): OnlineOrder
    {
        if ($order->isCancelled()) {
            throw new EcommerceRefused('A cancelled order holds no stock.');
        }
        $this->entityManager->wrapInTransaction(function () use ($order, $actor): void {
            $this->allocateInside($order, $actor);
            $this->entityManager->flush();
        });

        return $order;
    }

    public function cancel(OnlineOrder $order, mixed $reason, string $actor): OnlineOrder
    {
        $this->entityManager->wrapInTransaction(function () use ($order, $reason, $actor): void {
            EcommerceRefused::guard(static fn (): OnlineOrder => $order->cancel(is_string($reason) ? $reason : ''));
            $this->reservations->release($order);
            $this->event($order, 'cancelled', 'Cancelled: '.$order->getCancelReason().' Reserved stock was released.', $actor);
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Online order cancelled.', ['online_order_id' => $order->getId(), 'actor' => $actor]);

        return $order;
    }

    public function event(OnlineOrder $order, string $type, string $message, string $actor): void
    {
        $this->entityManager->persist(new OnlineOrderEvent($order, $type, $message, $actor));
    }

    /**
     * Reserves what the order still needs. With $hold false (stock reserved on payment) it only records what is in
     * stock now. With $refuseShort (a channel without backorders) a shortfall refuses the order, which rolls back.
     */
    private function allocateInside(OnlineOrder $order, string $actor, bool $hold = true, bool $refuseShort = false): void
    {
        $result = $this->reservations->reserve($order, $hold);
        $warehouse = $order->getChannel()->getWarehouse()->getCode();
        if ($refuseShort && $result['short'] !== []) {
            throw new EcommerceRefused(sprintf('%s does not accept backorders, and %s is short of %s. The order was not imported.', $order->getChannel()->getName(), $warehouse, $this->describe($result['short'])));
        }
        if (!$hold) {
            $this->event($order, 'awaiting_payment', sprintf('Stock is reserved when the order is paid%s.', $result['reserved'] === [] ? '' : sprintf(' (in stock in %s now: %s)', $warehouse, $this->describe($result['reserved']))), $actor);
        } elseif ($result['reserved'] !== []) {
            $this->event($order, 'reserved', sprintf('Reserved in %s: %s.', $warehouse, $this->describe($result['reserved'])), $actor);
        }
        if ($result['short'] !== []) {
            $this->event($order, 'stock_short', sprintf('Waiting for stock: %s.%s', $this->describe($result['short']), $order->getChannel()->allowsBackorders() ? ' The channel accepts backorders.' : ''), $actor);
        }
        if ($hold && $result['reserved'] === [] && $result['short'] === []) {
            $this->event($order, 'reserved', 'Nothing left to reserve.', $actor);
        }
    }

    private function payInside(OnlineOrder $order, mixed $reference, mixed $paidAt, string $actor, bool $allocate): void
    {
        $moment = $paidAt === null || $paidAt === '' ? new \DateTimeImmutable() : $this->moment($paidAt);
        EcommerceRefused::guard(static fn (): OnlineOrder => $order->markPaid(is_string($reference) ? $reference : '', $moment));
        $this->event($order, 'paid', sprintf('Paid %s %s (reference %s).', $this->money->formatMinor($order->getTotalMinor()), $order->getCurrency(), $order->getPaymentReference()), $actor);
        if ($allocate && $this->reservations->outstanding($order) !== []) {
            $this->allocateInside($order, $actor);
        }
    }

    private function reservesOnPayment(): bool
    {
        return $this->modules->setting('ecommerce', 'reserve_on_payment') === true;
    }

    /** Serializes payment, delivery and expiry of one order. */
    private function lockOrder(OnlineOrder $order): void
    {
        $this->entityManager->lock($order, LockMode::PESSIMISTIC_WRITE);
        $this->entityManager->refresh($order);
    }

    /** @param array<int, int> $quantities by product id */
    private function describe(array $quantities): string
    {
        $parts = [];
        foreach ($quantities as $productId => $quantity) {
            $parts[] = sprintf('%d × %s', $quantity, $this->products->find($productId)?->getSku() ?? '#'.$productId);
        }

        return implode(', ', $parts);
    }

    /**
     * Sales order items from the imported lines. A line names the product by SKU or id; its unit price is what the
     * channel charged, or the channel listing price when the import gives none.
     *
     * @return array{0: list<array{product_id: int, sku: string, description: string, quantity: int, unit_price_minor: int, line_total_minor: int}>, 1: int}
     */
    private function lines(SalesChannel $channel, mixed $raw): array
    {
        if (!is_array($raw) || $raw === [] || count($raw) > self::MAX_LINES) {
            throw EcommerceRefused::invalid(sprintf('An order has 1 to %d lines.', self::MAX_LINES));
        }
        $items = [];
        $total = 0;
        foreach (array_values($raw) as $index => $line) {
            $position = $index + 1;
            $line = is_array($line) ? $line : [];
            $product = $this->product($line, $position);
            if (in_array($product->getId(), array_column($items, 'product_id'), true)) {
                throw EcommerceRefused::invalid(sprintf('Line %d repeats %s; give each product once with its total quantity.', $position, $product->getSku()));
            }
            $quantity = $line['quantity'] ?? null;
            if (!is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
                throw EcommerceRefused::invalid(sprintf('Line %d: quantity must be a whole number from 1 to %d.', $position, self::MAX_QUANTITY));
            }
            $price = $this->unitPrice($channel, $product, $line['unit_price'] ?? null, $position);
            $lineTotal = $price * $quantity;
            $total += $lineTotal;
            if ($lineTotal > self::MAX_TOTAL_MINOR || $total > self::MAX_TOTAL_MINOR) {
                throw EcommerceRefused::invalid('The order total is too large.');
            }
            $items[] = ['product_id' => (int) $product->getId(), 'sku' => $product->getSku(), 'description' => $product->getName(), 'quantity' => $quantity, 'unit_price_minor' => $price, 'line_total_minor' => $lineTotal];
        }

        return [$items, $total];
    }

    /** @param array<string, mixed> $line */
    private function product(array $line, int $position): Product
    {
        $product = null;
        if (is_int($line['product_id'] ?? null)) {
            $product = $this->products->find($line['product_id']);
        } elseif (is_string($line['sku'] ?? null) && trim($line['sku']) !== '') {
            $product = $this->products->findOneBy(['sku' => trim($line['sku'])]);
        }
        if ($product === null) {
            throw EcommerceRefused::invalid(sprintf('Line %d: no product with this SKU or id.', $position));
        }
        if (!$product->isActive()) {
            throw EcommerceRefused::invalid(sprintf('Line %d: %s is inactive.', $position, $product->getSku()));
        }

        return $product;
    }

    private function unitPrice(SalesChannel $channel, Product $product, mixed $given, int $position): int
    {
        if ($given !== null) {
            $price = is_string($given) ? $this->money->parseMinor($given) : null;
            if ($price === null || $price < 0 || $price > self::MAX_TOTAL_MINOR) {
                throw EcommerceRefused::invalid(sprintf('Line %d: unit price must be a non-negative amount with at most two decimals.', $position));
            }

            return $price;
        }
        $listing = $this->listings->findOneBy(['channel' => $channel, 'product' => $product]);
        if (!$listing instanceof ChannelListing || !$listing->isPublished()) {
            throw EcommerceRefused::invalid(sprintf('Line %d: %s has no published price on %s; give the unit price.', $position, $product->getSku(), $channel->getName()));
        }

        return $listing->getPriceMinor();
    }

    private function moment(mixed $value): \DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            throw EcommerceRefused::invalid('Give the time as an ISO 8601 date-time (for example 2026-11-29T10:15:00+01:00).');
        }
        $moment = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value) ?: \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($moment === false) {
            throw EcommerceRefused::invalid('Give the time as an ISO 8601 date-time (for example 2026-11-29T10:15:00+01:00).');
        }
        if ($moment > new \DateTimeImmutable('+1 day')) {
            throw EcommerceRefused::invalid('The time lies in the future.');
        }

        return $moment;
    }
}
