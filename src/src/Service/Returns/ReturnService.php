<?php

namespace App\Service\Returns;

use App\Entity\CreditNote;
use App\Entity\InventoryReturn;
use App\Entity\OnlineOrder;
use App\Entity\PaymentRefund;
use App\Entity\ReturnRequest;
use App\Entity\Shipment;
use App\Entity\Warehouse;
use App\Repository\InventoryReturnRepository;
use App\Repository\OrderPaymentRepository;
use App\Repository\ProductRepository;
use App\Repository\ReturnRequestRepository;
use App\Repository\ShipmentRepository;
use App\Repository\StockMovementRepository;
use App\Service\Catalog\StockUnits;
use App\Service\CreditNoteService;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderInvoicing;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\Ecommerce\OrderTotals;
use App\Service\Fulfilment\BackorderAllocator;
use App\Service\InventoryValuationService;
use App\Service\InvoiceMoney;
use App\Service\Module\ModuleGate;
use App\Service\Payments\PaymentService;
use App\Service\StockLedger;
use App\Service\TaxCalculator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Returns of online orders (RMA): requested by customer service or the channel within the return window (consumers
 * always get the 14-day withdrawal period from delivery; outside it only with a manager's reason), received through
 * the inventory customer returns (restocked, or written off when damaged, valued either way), and resolved by a
 * refund or an exchange. The refund follows the payment rules (finance approval above the limit) and is worked out
 * from the order's fixed totals; when the order was invoiced it equals the credit note issued for the returned
 * lines, which is issued once the money has gone back. An exchange is the return plus a new order at no charge.
 */
final class ReturnService
{
    public const WITHDRAWAL_DAYS = 14;

    public function __construct(
        private readonly ReturnRequestRepository $returns,
        private readonly InventoryReturnRepository $inventoryReturns,
        private readonly ShipmentRepository $shipments,
        private readonly StockMovementRepository $movements,
        private readonly ProductRepository $products,
        private readonly OrderPaymentRepository $payments,
        private readonly StockUnits $units,
        private readonly StockLedger $stock,
        private readonly InventoryValuationService $valuation,
        private readonly OnlineOrderService $orders,
        private readonly OnlineOrderInvoicing $invoicing,
        private readonly CreditNoteService $creditNotes,
        private readonly PaymentService $paymentService,
        private readonly BackorderAllocator $backorders,
        private readonly TaxCalculator $calculator,
        private readonly InvoiceMoney $money,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array<int, int> dispatched quantity per product id that is not yet asked back */
    public function returnable(OnlineOrder $order): array
    {
        $left = [];
        foreach ($this->dispatchedShipments($order) as $shipment) {
            foreach ($shipment->getItems() as $line) {
                $left[$line['product_id']] = ($left[$line['product_id']] ?? 0) + $line['quantity'];
            }
        }
        foreach ($this->returns->findBy(['order' => $order]) as $return) {
            if ($return->getStatus() !== 'rejected') {
                foreach ($return->getLines() as $line) {
                    $left[$line['product_id']] = ($left[$line['product_id']] ?? 0) - ($line['received'] ?? $line['quantity']);
                }
            }
        }

        return array_filter($left, static fn (int $quantity): bool => $quantity > 0);
    }

    /** The last day returns are accepted: delivery (or the last dispatch) plus the window. */
    public function windowEndsOn(OnlineOrder $order): \DateTimeImmutable
    {
        $shipped = array_map(static fn (Shipment $shipment): \DateTimeImmutable => $shipment->getShippedAt(), $this->dispatchedShipments($order));
        $base = ($order->getDeliveredAt() ?? ($shipped === [] ? new \DateTimeImmutable('today') : max($shipped)))->setTime(0, 0);
        $days = (int) $this->modules->setting('ecommerce', 'return_window_days');
        if (!($order->getCustomer()?->isBusiness() ?? false)) {
            $days = max($days, self::WITHDRAWAL_DAYS);
        }

        return $base->modify(sprintf('+%d days', $days));
    }

    /** @param array<string, mixed> $input reason, note, resolution, refund_shipping, lines [{sku|product_id, quantity}], override_reason */
    public function request(OnlineOrder $order, array $input, string $actor, bool $isManager): ReturnRequest
    {
        if ($order->isCancelled()) {
            throw new EcommerceRefused('A cancelled order has nothing to return.');
        }
        $returnable = $this->returnable($order);
        if ($returnable === []) {
            throw new EcommerceRefused('Nothing of this order has been dispatched that is not asked back already.');
        }
        $lines = [];
        foreach (is_array($input['lines'] ?? null) ? array_values($input['lines']) : [] as $index => $raw) {
            $raw = is_array($raw) ? $raw : [];
            $product = is_int($raw['product_id'] ?? null) ? $this->products->find($raw['product_id']) : (is_string($raw['sku'] ?? null) ? $this->products->findOneBy(['sku' => trim($raw['sku'])]) : null);
            $quantity = $raw['quantity'] ?? null;
            if ($product === null || !isset($returnable[$product->getId()])) {
                throw EcommerceRefused::invalid(sprintf('Line %d: this product was not dispatched on the order.', $index + 1));
            }
            if (!is_int($quantity) || $quantity < 1 || $quantity > $returnable[$product->getId()]) {
                throw EcommerceRefused::invalid(sprintf('Line %d: at most %d × %s can be returned.', $index + 1, $returnable[$product->getId()], $product->getSku()));
            }
            $returnable[$product->getId()] -= $quantity;
            $lines[] = ['product_id' => (int) $product->getId(), 'sku' => $product->getSku(), 'description' => $product->getName(), 'quantity' => $quantity];
        }
        $windowEnds = $this->windowEndsOn($order);
        $return = EcommerceRefused::guard(static fn (): ReturnRequest => new ReturnRequest($order, (string) ($input['reason'] ?? ''), is_string($input['note'] ?? null) ? $input['note'] : '', (string) ($input['resolution'] ?? 'refund'), $lines, ($input['refund_shipping'] ?? false) === true, $windowEnds, $actor));
        if (new \DateTimeImmutable('today') > $windowEnds) {
            $override = is_string($input['override_reason'] ?? null) ? $input['override_reason'] : '';
            if (!$isManager || trim($override) === '') {
                throw new EcommerceRefused(sprintf('The return window ended on %s; an e-commerce manager can accept it with a reason (override_reason).', $windowEnds->format('Y-m-d')));
            }
            EcommerceRefused::guard(static fn () => $return->overrideWindow($override, $actor));
        }
        $this->entityManager->persist($return);
        $this->entityManager->flush();
        $return->numbered();
        $this->orders->event($order, 'return_requested', sprintf('Return %s asked for: %s (%s).', $return->getNumber(), $this->describe($lines), $return->getReason()), $actor);
        $this->entityManager->flush();

        return $return;
    }

    public function approve(ReturnRequest $return, string $actor): ReturnRequest
    {
        EcommerceRefused::guard(static fn () => $return->approve($actor));
        $this->orders->event($return->getOrder(), 'return_approved', sprintf('Return %s approved; the customer may send the items.', $return->getNumber()), $actor);
        $this->entityManager->flush();

        return $return;
    }

    public function reject(ReturnRequest $return, string $actor): ReturnRequest
    {
        EcommerceRefused::guard(static fn () => $return->reject($actor));
        $this->orders->event($return->getOrder(), 'return_rejected', sprintf('Return %s rejected.', $return->getNumber()), $actor);
        $this->entityManager->flush();

        return $return;
    }

    /**
     * Takes the parcel in: each line is restocked as a customer return of the shipment it left with, and damaged
     * units are written off right after, so stock and valuation follow what came back.
     *
     * @param list<mixed> $received [{product_id, quantity, condition: sellable|damaged}]
     */
    public function receive(ReturnRequest $return, Warehouse $warehouse, array $received, \DateTimeImmutable $date, string $actor): ReturnRequest
    {
        if (!$warehouse->isActive()) {
            throw EcommerceRefused::invalid('Choose an active warehouse.');
        }
        $asked = array_column($return->getLines(), 'quantity', 'product_id');
        $rows = [];
        foreach ($received as $index => $row) {
            $row = is_array($row) ? $row : [];
            [$productId, $quantity, $condition] = [$row['product_id'] ?? null, $row['quantity'] ?? null, $row['condition'] ?? 'sellable'];
            if (!is_int($productId) || !isset($asked[$productId]) || !is_int($quantity) || $quantity < 0 || $quantity > $asked[$productId] || !in_array($condition, ['sellable', 'damaged'], true)) {
                throw EcommerceRefused::invalid(sprintf('Line %d: a product of the return, a quantity up to what was asked back, and the condition sellable or damaged.', $index + 1));
            }
            $rows[] = ['product_id' => $productId, 'received' => $quantity, 'condition' => $condition];
        }
        if (array_sum(array_column($rows, 'received')) === 0) {
            throw EcommerceRefused::invalid('Nothing was received.');
        }

        $this->entityManager->wrapInTransaction(function () use ($return, $warehouse, $rows, $date, $actor): void {
            EcommerceRefused::guard(static fn () => $return->receive($rows));
            foreach ($rows as $row) {
                $left = $row['received'];
                foreach ($this->dispatchedShipments($return->getOrder()) as $shipment) {
                    $line = null;
                    foreach ($shipment->getItems() as $item) {
                        $line = $item['product_id'] === $row['product_id'] ? $item : $line;
                    }
                    if ($left === 0 || $line === null) {
                        continue;
                    }
                    $already = 0;
                    foreach ($this->inventoryReturns->findForSource('customer', 'sales_shipment', (int) $shipment->getId()) as $previous) {
                        foreach ($previous->getItems() as $item) {
                            $already += $item['product_id'] === $row['product_id'] ? $item['quantity'] : 0;
                        }
                    }
                    $take = min($left, $line['quantity'] - $already);
                    if ($take < 1) {
                        continue;
                    }
                    $left -= $take;
                    $this->restock($return, $shipment, $warehouse, ['product_id' => $row['product_id'], 'description' => $line['description'], 'quantity' => $take] + (isset($line['components']) ? ['components' => $line['components']] : []), $row['condition'], $date);
                }
                if ($left > 0) {
                    throw new EcommerceRefused('More came back than left with the order\'s shipments.');
                }
            }
            $summary = implode(', ', array_map(fn (array $row): string => sprintf('%d × %s %s', $row['received'], $this->products->find($row['product_id'])?->getSku(), $row['condition']), array_filter($rows, static fn (array $row): bool => $row['received'] > 0)));
            $this->orders->event($return->getOrder(), 'return_received', sprintf('Return %s received in %s: %s.', $return->getNumber(), $warehouse->getCode(), $summary), $actor);
            $this->entityManager->flush();
        });
        $sellable = [];
        foreach ($rows as $row) {
            if ($row['condition'] === 'sellable' && $row['received'] > 0) {
                $sellable = array_merge($sellable, array_keys($this->units->unitsOf($this->products->find($row['product_id']))));
            }
        }
        $this->backorders->afterStockIn($warehouse, array_values(array_unique($sellable)), $actor);

        return $return;
    }

    /**
     * The money for what came back (and the shipping, when the return says so). When the order's invoice is issued
     * the amount is the credit note's gross; the credit note follows once the refund is done.
     *
     * @return array{refund_minor: int, credit_lines: list<array{description: string, amount: string, tax_code: ?string}>}
     */
    public function plan(ReturnRequest $return): array
    {
        $order = $return->getOrder();
        $totals = $order->getTotals();
        $items = $order->getSalesOrder()->getItems();
        $gross = 0;
        $net = [];
        foreach ($return->getLines() as $line) {
            $received = $line['received'] ?? 0;
            foreach ($items as $index => $item) {
                if ($item['product_id'] !== $line['product_id'] || $received < 1) {
                    continue;
                }
                $snapshot = $totals['lines'][$index] ?? ['gross_minor' => $item['line_total_minor'], 'net_minor' => $item['line_total_minor']];
                $gross += OrderTotals::share($snapshot['gross_minor'], [$received, $item['quantity'] - $received])[0];
                $net[] = ['description' => sprintf('Return %s: %d × %s %s', $return->getNumber(), $received, $item['sku'], $item['description']), 'net' => OrderTotals::share($snapshot['net_minor'], [$received, $item['quantity'] - $received])[0]];
            }
        }
        if ($return->refundsShipping() && $totals !== null && $totals['shipping']['gross_minor'] > 0) {
            $gross += $totals['shipping']['gross_minor'];
            $net[] = ['description' => sprintf('Return %s: shipping', $return->getNumber()), 'net' => $totals['shipping']['net_minor']];
        }
        $code = $totals['tax_code'] ?? null;
        $invoice = $this->invoicing->existing($order);
        $lines = array_map(fn (array $row): array => ['description' => mb_substr($row['description'], 0, 255), 'amount' => $this->money->formatMinor($row['net']), 'tax_code' => $code], array_filter($net, static fn (array $row): bool => $row['net'] > 0));
        if ($invoice !== null && $invoice->getStatus() !== 'draft' && $invoice->getTaxBreakdown() !== [] && $lines !== []) {
            // Exactly what the credit note will total, with the invoice's rounding.
            $result = $this->calculator->calculate(array_map(static fn (array $row): array => ['net_minor' => $row['net'], 'rate_bp' => (int) ($totals['rate_bp'] ?? 0), 'code' => $code], array_values(array_filter($net, static fn (array $row): bool => $row['net'] > 0))), $invoice->getTaxRounding() ?? 'per_rate_group');
            $gross = $result['gross_minor'];
        }

        return ['refund_minor' => $gross, 'credit_lines' => array_values($lines)];
    }

    /** Refunds a received return through the order's payment (finance approval above the limit). */
    public function refund(ReturnRequest $return, string $actor, bool $isFinance): ReturnRequest
    {
        if ($return->getResolution() !== 'refund' || $return->getStatus() !== 'received') {
            throw new EcommerceRefused('Only a received return asking for a refund can be refunded.');
        }
        $plan = $this->plan($return);
        if ($plan['refund_minor'] < 1) {
            throw new EcommerceRefused('Nothing was received that can be refunded.');
        }
        $this->paymentService->ensureRecorded($return->getOrder());
        $payment = null;
        foreach ($this->payments->findBy(['order' => $return->getOrder()], ['id' => 'DESC']) as $candidate) {
            $payment ??= $candidate->netMinor() >= $plan['refund_minor'] && $candidate->getStatus() !== 'disputed' ? $candidate : null;
        }
        if ($payment === null) {
            throw new EcommerceRefused('The order has no payment that can take this refund; record the payment first (or refund it by hand and credit the invoice).');
        }
        $refund = $this->entityManager->wrapInTransaction(fn (): PaymentRefund => $this->paymentService->requestRefund($payment, $plan['refund_minor'], sprintf('Return %s', $return->getNumber()), $actor, $isFinance));
        $return->refunding($plan['refund_minor'], $refund);
        $this->entityManager->flush();
        if ($refund->getStatus() === 'completed') {
            $this->credit($return, $actor);
        }

        return $return;
    }

    /** Called when finance decides on a refund: a completed refund of a return gets its credit note. */
    public function afterRefundDecision(PaymentRefund $refund, string $actor): void
    {
        $return = $this->returns->findOneBy(['refund' => $refund]);
        if ($return === null) {
            return;
        }
        if ($refund->getStatus() === 'completed') {
            $this->credit($return, $actor);
        }
    }

    /** @param list<mixed> $replacements [{sku, quantity}] */
    public function exchange(ReturnRequest $return, array $replacements, string $actor): ReturnRequest
    {
        if ($return->getResolution() !== 'exchange' || $return->getStatus() !== 'received') {
            throw new EcommerceRefused('Only a received return asking for an exchange can be exchanged.');
        }
        $order = $return->getOrder();
        $lines = [];
        foreach ($replacements as $line) {
            $lines[] = ['sku' => is_array($line) ? ($line['sku'] ?? null) : null, 'quantity' => is_array($line) ? ($line['quantity'] ?? null) : null, 'unit_price' => '0.00'];
        }
        $address = $order->getShippingAddressData();
        $replacement = $this->orders->import($order->getChannel(), [
            'external_order_id' => $return->getNumber().'-X', 'placed_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'customer' => ['name' => $order->getCustomerName(), 'email' => $order->getCustomerEmail()],
            'shipping_address' => $address?->toArray() ?? $order->getShippingAddress(), 'lines' => $lines,
            'payment' => ['reference' => 'Exchange '.$return->getNumber()],
        ], $actor)['order'];
        $return->exchanged($replacement);
        $this->orders->event($order, 'exchanged', sprintf('Return %s exchanged for order %s.', $return->getNumber(), $replacement->getExternalOrderId()), $actor);
        $this->entityManager->flush();

        return $return;
    }

    private function credit(ReturnRequest $return, string $actor): void
    {
        $invoice = $this->invoicing->existing($return->getOrder());
        $note = null;
        $plan = $this->plan($return);
        if ($invoice !== null && in_array($invoice->getStatus(), ['issued', 'partially_paid'], true) && $plan['credit_lines'] !== []) {
            $lines = $invoice->getTaxBreakdown() === [] ? array_map(static fn (array $line): array => ['tax_code' => null] + $line, $plan['credit_lines']) : $plan['credit_lines'];
            try {
                $note = $this->creditNotes->issue($invoice, sprintf('Return %s', $return->getNumber()), $lines, new \DateTimeImmutable('today'), $actor);
                $return->getRefund()?->forCreditNote($note);
            } catch (\DomainException|\InvalidArgumentException $exception) {
                $this->orders->event($return->getOrder(), 'credit_failed', sprintf('The credit note for %s could not be issued: %s', $return->getNumber(), $exception->getMessage()), $actor);
            }
        }
        $return->refunded($note);
        $this->orders->event($return->getOrder(), 'return_refunded', sprintf('Return %s refunded: %s %s%s.', $return->getNumber(), $this->money->formatMinor((int) $return->getRefundMinor()), $return->getOrder()->getCurrency(), $note !== null ? ', credit note '.$note->getCreditNoteNumber() : ''), $actor);
        $this->entityManager->flush();
    }

    /** @param array{product_id: int, description: string, quantity: int, components?: list<array{product_id: int, quantity: int}>} $line */
    private function restock(ReturnRequest $return, Shipment $shipment, Warehouse $warehouse, array $line, string $condition, \DateTimeImmutable $date): void
    {
        $inventoryReturn = new InventoryReturn('customer', $warehouse, 'sales_shipment', (int) $shipment->getId(), [$line], $date, $return->getNumber());
        $this->entityManager->persist($inventoryReturn);
        $this->entityManager->flush();
        foreach ($this->units->expand([$line]) as $productId => $quantity) {
            $product = $this->products->find($productId);
            $this->stock->record($product, $warehouse, 'customer_return', $quantity, 'inventory_return', $inventoryReturn->getId(), $date, $return->getNumber());
            if ($this->valuation->isEnabled()) {
                $this->entityManager->flush();
                $this->valuation->recordCustomerReturn((int) $inventoryReturn->getId(), (int) $shipment->getId(), $product, $warehouse, $quantity, $date);
            }
            if ($condition === 'damaged') {
                $movement = $this->stock->record($product, $warehouse, 'adjustment_out', -$quantity, 'adjustment', null, $date, 'Written off from return '.$return->getNumber());
                $this->entityManager->flush();
                if ($this->valuation->isEnabled()) {
                    $this->valuation->recordAdjustment((int) $movement->getId(), $product, $warehouse, -$quantity, $date, null, null);
                }
            }
        }
    }

    /** @return list<Shipment> shipments of the order that left a warehouse */
    private function dispatchedShipments(OnlineOrder $order): array
    {
        return array_values(array_filter($this->shipments->findForOrder((int) $order->getSalesOrder()->getId()), fn (Shipment $shipment): bool => $this->movements->hasSource('sales_shipment', (int) $shipment->getId())));
    }

    /** @param list<array{sku: string, quantity: int}> $lines */
    private function describe(array $lines): string
    {
        return implode(', ', array_map(static fn (array $line): string => sprintf('%d × %s', $line['quantity'], $line['sku']), $lines));
    }
}
