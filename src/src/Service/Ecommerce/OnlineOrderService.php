<?php

namespace App\Service\Ecommerce;

use App\Entity\ChannelListing;
use App\Entity\OnlineOrder;
use App\Entity\OnlineOrderEvent;
use App\Entity\PostalAddress;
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
 *
 * Gift cards (products of kind gift_card) are sold in an order of their own, without shipping or discount and without
 * VAT (TaxTreatment::voucher()); the cards are issued when the order is paid and cancelled with it.
 */
final class OnlineOrderService
{
    private const MAX_LINES = 200;
    private const MAX_QUANTITY = 100_000;
    /** 10 million in the order currency: keeps every proportional share inside integer range. */
    private const MAX_TOTAL_MINOR = 1_000_000_000;

    public function __construct(
        private readonly OnlineOrderRepository $orders,
        private readonly ChannelListingRepository $listings,
        private readonly ProductRepository $products,
        private readonly StockReservations $reservations,
        private readonly InvoiceMoney $money,
        private readonly ModuleGate $modules,
        private readonly \App\Service\Catalog\StockUnits $units,
        private readonly \App\Service\Customer\CustomerService $customers,
        private readonly TaxTreatment $tax,
        private readonly OrderTotals $totals,
        private readonly OnlineOrderInvoicing $invoicing,
        private readonly \App\Service\Promotion\PromotionEngine $promotions,
        private readonly EcommerceEvents $events,
        private readonly \App\Service\Payments\GiftCards $giftCards,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /**
     * The customer is found by email or created as a guest; a customer linked to a business client (B2B account)
     * bills that client, everyone else the channel's client account. Addresses may be structured (name, line1,
     * postal_code, city, country, ...) or, for the shipping address, free text.
     *
     * Prices are as charged on the channel (net, or tax-inclusive when the channel's prices include tax). The VAT
     * treatment follows the destination and the buyer (TaxTreatment); the totals are fixed at import (OrderTotals).
     *
     * @param array<string, mixed> $input external_order_id, placed_at, customer {name, email, phone, marketing_consent},
     *                                    shipping_address, billing_address, lines [{sku|product_id, quantity, unit_price?}],
     *                                    shipping {amount}?, discount {amount, code?}?, payment {reference}?
     * @return array{order: OnlineOrder, created: bool}
     */
    public function import(SalesChannel $channel, array $input, string $actor, string $consentSource = 'channel_import'): array
    {
        if (!$channel->isActive()) {
            throw new EcommerceRefused('The channel is inactive; activate it before importing its orders.');
        }
        $externalId = is_string($input['external_order_id'] ?? null) ? trim($input['external_order_id']) : '';
        $existing = $externalId === '' ? null : $this->orders->findOneBy(['channel' => $channel, 'externalOrderId' => $externalId]);
        if ($existing !== null) {
            return ['order' => $existing, 'created' => false];
        }
        [$items, $goods] = $this->lines($channel, $input['lines'] ?? null);
        $shippingMinor = $this->amount($input['shipping']['amount'] ?? null, 'shipping charge');
        $giftCardLines = count(array_filter($items, fn (array $line): bool => (bool) $this->products->find($line['product_id'])?->isGiftCard()));
        // A channel that applied its own discount sends the amount; otherwise promotions are worked out here.
        $channelDiscount = is_array($input['discount'] ?? null) && ($input['discount']['amount'] ?? null) !== null;
        $discountMinor = $this->amount($input['discount']['amount'] ?? null, 'discount');
        $promotionCode = is_string($input['promotion_code'] ?? null) && trim($input['promotion_code']) !== '' ? $input['promotion_code'] : null;
        if ($channelDiscount && $promotionCode !== null) {
            throw EcommerceRefused::invalid('Send either the discount the channel applied or a promotion code, not both.');
        }
        $placedAt = $this->moment($input['placed_at'] ?? null);
        $customer = is_array($input['customer'] ?? null) ? $input['customer'] : [];
        $payment = is_array($input['payment'] ?? null) ? $input['payment'] : null;
        $shipping = is_array($input['shipping_address'] ?? null) ? EcommerceRefused::guard(static fn (): PostalAddress => PostalAddress::fromArray($input['shipping_address'], 'shipping address')) : null;
        $billing = is_array($input['billing_address'] ?? null) ? EcommerceRefused::guard(static fn (): PostalAddress => PostalAddress::fromArray($input['billing_address'], 'billing address')) : null;
        $shippingText = $shipping?->format() ?? (is_string($input['shipping_address'] ?? null) ? $input['shipping_address'] : '');
        $discountCode = is_string($input['discount']['code'] ?? null) ? mb_substr(trim($input['discount']['code']), 0, 64) : null;
        $giftCardSale = $giftCardLines > 0;
        if ($giftCardSale) {
            if (!$this->giftCards->isEnabled()) {
                throw new EcommerceRefused('Gift cards are not sold; turn them on in the payments module settings.');
            }
            if ($giftCardLines < count($items)) {
                throw EcommerceRefused::invalid('Gift cards are sold in an order of their own, without other products.');
            }
            if ($shippingMinor > 0 || $discountMinor > 0 || $promotionCode !== null) {
                throw EcommerceRefused::invalid('A gift card order has no shipping charge and no discount.');
            }
            if (in_array(0, array_column($items, 'unit_price_minor'), true)) {
                throw EcommerceRefused::invalid('A gift card is sold at its value, which must be positive.');
            }
        }

        try {
            $order = $this->entityManager->wrapInTransaction(function () use ($channel, $externalId, $items, $goods, $shippingMinor, $discountMinor, $discountCode, $channelDiscount, $promotionCode, $placedAt, $customer, $shipping, $billing, $shippingText, $payment, $actor, $consentSource, $giftCardSale): OnlineOrder {
                $buyer = $this->customers->forOrder($customer, $consentSource, $actor);
                $promotion = null;
                if (!$giftCardSale && !$channelDiscount && ($promotionCode !== null || ($channel->getKind() === 'own_webshop' && $this->promotions->isEnabled()))) {
                    $promotion = $this->promotions->evaluate($channel, array_map(static fn (array $line): array => ['product_id' => $line['product_id'], 'quantity' => $line['quantity'], 'unit_price_minor' => $line['unit_price_minor']], $items), $promotionCode, $buyer, new \DateTimeImmutable());
                    [$discountMinor, $discountCode] = [$promotion['discount_minor'], $promotion['code']];
                    if ($promotion['free_shipping']) {
                        $shippingMinor = 0;
                    }
                }
                $business = $buyer->getClient();
                $treatment = $giftCardSale ? $this->tax->voucher() : $this->tax->decide($shipping?->country, $business?->getVatNumber(), $business?->getCountryCode(), $channel->getCurrency(), $goods);
                $totals = $this->totals->calculate(array_column($items, 'line_total_minor'), $discountMinor, $shippingMinor, $channel->pricesIncludeTax(), $treatment) + ['discount_code' => $discountCode];
                foreach ($totals['lines'] as $index => $line) {
                    // The sales order carries the goods net of discount and tax, like any other sales order.
                    $items[$index]['discount_minor'] = $line['discount_minor'];
                    $items[$index]['line_total_minor'] = $line['net_minor'];
                }
                $salesOrder = new SalesDocument('sales_order', $business ?? $channel->getClient(), $channel->getCurrency(), $items, array_sum(array_column($totals['lines'], 'net_minor')));
                $order = EcommerceRefused::guard(static fn (): OnlineOrder => new OnlineOrder($channel, $externalId, $salesOrder, (string) ($customer['name'] ?? ''), (string) ($customer['email'] ?? ''), $shippingText, $placedAt));
                $order->address($buyer, $shipping, $billing);
                $order->applyTotals($totals);
                $this->entityManager->persist($salesOrder);
                $this->entityManager->persist($order);
                $this->entityManager->flush();
                $prefix = (string) $this->modules->setting('ecommerce', 'order_number_prefix');
                $salesOrder->setDocumentNumber(sprintf('%s-%s-%06d', $prefix === '' ? 'SO' : $prefix, (new \DateTimeImmutable())->format('Y'), $salesOrder->getId()));
                $this->event($order, 'imported', sprintf('Order %s imported from %s: %d line(s), %s %s (%s).', $externalId, $channel->getName(), count($items), $this->money->formatMinor($order->getTotalMinor()), $channel->getCurrency(), $totals['note']), $actor);
                if ($promotion !== null && $promotion['applied'] !== []) {
                    $this->promotions->redeem($promotion['applied'], $order, $buyer);
                    $this->event($order, 'promotion', 'Promotions: '.implode(', ', array_map(fn (array $applied): string => sprintf('%s (%s)', $applied['promotion']->getCode() ?? $applied['promotion']->getName(), $applied['promotion']->getKind() === 'free_shipping' ? 'free shipping' : '−'.$this->money->formatMinor($applied['amount_minor'])), $promotion['applied'])).'.', $actor);
                }
                $hold = $payment !== null || !$this->reservesOnPayment();
                $this->allocateInside($order, $actor, $hold, !$channel->allowsBackorders());
                if ($payment !== null) {
                    $this->payInside($order, $payment['reference'] ?? null, $payment['paid_at'] ?? null, $actor, false);
                }
                $this->entityManager->flush();
                if ($payment !== null) {
                    $this->invoicing->automatically($order, OnlineOrderInvoicing::ON_PAYMENT, $actor, $this);
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            throw new EcommerceRefused('Another request stored this order or its customer at the same moment; import it again.');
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
            $this->invoicing->automatically($order, OnlineOrderInvoicing::ON_PAYMENT, $actor, $this);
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
            $invoice = $this->invoicing->existing($order);
            if ($invoice !== null && $invoice->getStatus() !== 'draft') {
                throw new EcommerceRefused('The order has an issued invoice; refund it with a credit note instead of cancelling.');
            }
            if ($order->isGiftCardSale() && !$order->isCancelled()) {
                $this->giftCards->voidForCancelledOrder($order, $actor);
            }
            EcommerceRefused::guard(static fn (): OnlineOrder => $order->cancel(is_string($reason) ? $reason : ''));
            $this->promotions->releaseFor($order);
            if ($invoice !== null) {
                $this->entityManager->remove($invoice);
                $this->event($order, 'invoice_removed', sprintf('Draft invoice %s removed with the cancellation.', $invoice->getInvoiceNumber()), $actor);
            }
            $this->reservations->release($order);
            $this->event($order, 'cancelled', 'Cancelled: '.$order->getCancelReason().' Reserved stock was released.', $actor);
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Online order cancelled.', ['online_order_id' => $order->getId(), 'actor' => $actor]);

        return $order;
    }

    /** Writes a timeline entry and publishes what the channel's webhooks subscribe to (same transaction). */
    public function event(OnlineOrder $order, string $type, string $message, string $actor): void
    {
        $this->entityManager->persist(new OnlineOrderEvent($order, $type, $message, $actor));
        $this->events->orderEvent($order, $type);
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
        $where = implode('; ', array_map(fn (string $code, array $quantities): string => sprintf('%s: %s', $code, $this->describe($quantities)), array_keys($result['by_warehouse']), $result['by_warehouse']));
        if (!$hold) {
            $this->event($order, 'awaiting_payment', sprintf('Stock is reserved when the order is paid%s.', $result['reserved'] === [] ? '' : sprintf(' (in stock now in %s)', $where)), $actor);
        } elseif ($result['reserved'] !== []) {
            $this->event($order, 'reserved', count($result['by_warehouse']) === 1 ? sprintf('Reserved in %s: %s.', array_key_first($result['by_warehouse']), $this->describe($result['reserved'])) : sprintf('Reserved in %s.', $where), $actor);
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
        if ($order->isGiftCardSale()) {
            $this->entityManager->flush();
            $this->giftCards->issueForOrder($order, $actor);
        }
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
            $bundle = EcommerceRefused::guard(fn (): array => $this->units->snapshot($product));
            $items[] = ['product_id' => (int) $product->getId(), 'sku' => $product->getSku(), 'description' => $product->getName(), 'quantity' => $quantity, 'unit_price_minor' => $price, 'line_total_minor' => $lineTotal] + $bundle;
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

        return $listing->priceAt(new \DateTimeImmutable());
    }

    private function amount(mixed $value, string $label): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        $minor = is_string($value) ? $this->money->parseMinor($value) : null;
        if ($minor === null || $minor > self::MAX_TOTAL_MINOR) {
            throw EcommerceRefused::invalid(sprintf('The %s must be a non-negative amount with at most two decimals.', $label));
        }

        return $minor;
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
