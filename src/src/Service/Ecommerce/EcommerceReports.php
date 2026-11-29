<?php

namespace App\Service\Ecommerce;

use App\Entity\InventoryValuation;
use App\Entity\OnlineOrder;
use App\Entity\StockMovement;
use App\Repository\CreditNoteRepository;
use App\Repository\InventoryValuationRepository;
use App\Repository\OnlineOrderRepository;
use App\Repository\OrderPaymentRepository;
use App\Repository\PayoutLineRepository;
use App\Repository\PayoutRepository;
use App\Repository\ProductRepository;
use App\Repository\ReturnRequestRepository;
use App\Repository\ShipmentRepository;
use App\Repository\StockMovementRepository;
use App\Service\Catalog\StockUnits;
use Doctrine\ORM\EntityManagerInterface;

/**
 * E-commerce reports, all in integer minor units of one currency and built from the totals fixed on each order
 * (never recalculated): sales by channel, product and country with the average order value; gross margin per order
 * from the valued dispatch cost, returns and payment fees; return rates by product and reason; stock cover and slow
 * movers; the OSS and IOSS VAT by destination country and rate (less credit notes); and the reconciliation of orders,
 * invoices, payments and payouts.
 */
final class EcommerceReports
{
    public function __construct(
        private readonly OnlineOrderRepository $orders,
        private readonly ShipmentRepository $shipments,
        private readonly InventoryValuationRepository $valuations,
        private readonly OrderPaymentRepository $payments,
        private readonly PayoutRepository $payouts,
        private readonly PayoutLineRepository $payoutLines,
        private readonly ReturnRequestRepository $returns,
        private readonly CreditNoteRepository $creditNotes,
        private readonly StockMovementRepository $movements,
        private readonly ProductRepository $products,
        private readonly StockReservations $reservations,
        private readonly StockUnits $units,
        private readonly OnlineOrderInvoicing $invoicing,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<OnlineOrder> orders placed in the period in the currency, cancelled ones left out, and orders of gift
     *                           cards too (they are not sales: the goods are counted when the cards are spent)
     */
    public function ordersIn(\DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): array
    {
        return array_values(array_filter(
            $this->entityManager->createQueryBuilder()->select('online')->from(OnlineOrder::class, 'online')
                ->andWhere('online.placedAt >= :from AND online.placedAt < :to')->andWhere('online.currency = :currency')->andWhere('online.status = :open')
                ->setParameter('from', $from)->setParameter('to', $to->modify('+1 day'))->setParameter('currency', $currency)->setParameter('open', 'open')
                ->orderBy('online.placedAt', 'ASC')->getQuery()->getResult(),
            static fn (OnlineOrder $order): bool => !$order->isGiftCardSale(),
        ));
    }

    /** @return array<string, mixed> */
    public function sales(\DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): array
    {
        $channels = [];
        $products = [];
        $countries = [];
        $total = ['orders' => 0, 'gross_minor' => 0, 'net_minor' => 0, 'tax_minor' => 0, 'discount_minor' => 0, 'shipping_minor' => 0];
        foreach ($this->ordersIn($from, $to, $currency) as $order) {
            $figures = $this->figures($order);
            $channel = $order->getChannel()->getCode();
            $country = $order->getShippingCountry() ?? '--';
            foreach ([&$total, &$channels[$channel], &$countries[$country]] as &$bucket) {
                $bucket ??= ['orders' => 0, 'gross_minor' => 0, 'net_minor' => 0, 'tax_minor' => 0, 'discount_minor' => 0, 'shipping_minor' => 0];
                ++$bucket['orders'];
                foreach (['gross_minor', 'net_minor', 'tax_minor', 'discount_minor', 'shipping_minor'] as $key) {
                    $bucket[$key] += $figures[$key];
                }
            }
            unset($bucket);
            foreach ($order->getSalesOrder()->getItems() as $index => $line) {
                $products[$line['sku']] ??= ['sku' => $line['sku'], 'description' => $line['description'], 'units' => 0, 'net_minor' => 0];
                $products[$line['sku']]['units'] += $line['quantity'];
                $products[$line['sku']]['net_minor'] += (int) ($order->getTotals()['lines'][$index]['net_minor'] ?? $line['line_total_minor']);
            }
        }
        $withAverage = static fn (array $bucket): array => $bucket + ['average_order_minor' => $bucket['orders'] > 0 ? intdiv($bucket['gross_minor'] * 2 + $bucket['orders'], $bucket['orders'] * 2) : 0];
        uasort($products, static fn (array $a, array $b): int => [$b['net_minor'], $a['sku']] <=> [$a['net_minor'], $b['sku']]);
        ksort($channels);
        ksort($countries);

        return [
            'total' => $withAverage($total),
            'by_channel' => array_map(static fn (string $code, array $bucket): array => ['channel' => $code] + $withAverage($bucket), array_keys($channels), $channels),
            'by_country' => array_map(static fn (string $code, array $bucket): array => ['country' => $code === '--' ? null : $code] + $withAverage($bucket), array_keys($countries), $countries),
            'by_product' => array_values($products),
        ];
    }

    /**
     * Gross margin per order: goods revenue net of tax and discount (shipping included) less the valued cost of what
     * was dispatched, plus the cost of what came back, less payment provider fees. Orders without valued dispatches
     * show no cost (valuation off or not shipped yet).
     *
     * @return array<string, mixed>
     */
    public function margins(\DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): array
    {
        $rows = [];
        $sum = ['revenue_minor' => 0, 'cost_minor' => 0, 'fees_minor' => 0, 'margin_minor' => 0];
        foreach ($this->ordersIn($from, $to, $currency) as $order) {
            $revenue = $this->figures($order)['net_minor'] - $this->creditedNet($order);
            $cost = 0;
            foreach ($this->shipments->findForOrder((int) $order->getSalesOrder()->getId()) as $shipment) {
                foreach ($this->valuations->forSource('sales_shipment', (int) $shipment->getId(), InventoryValuation::DISPATCH) as $dispatch) {
                    $cost += -$dispatch->getValueMinor();
                }
                foreach ($this->entityManager->getRepository(\App\Entity\InventoryReturn::class)->findBy(['returnType' => 'customer', 'sourceType' => 'sales_shipment', 'sourceId' => $shipment->getId()]) as $return) {
                    foreach ($this->valuations->forSource('inventory_return', (int) $return->getId(), InventoryValuation::CUSTOMER_RETURN) as $back) {
                        $cost -= $back->getValueMinor();
                    }
                }
            }
            $fees = array_sum(array_map(static fn ($payment): int => $payment->getFeeMinor(), $this->payments->findBy(['order' => $order])));
            $margin = $revenue - $cost - $fees;
            $rows[] = ['order_id' => $order->getId(), 'external_order_id' => $order->getExternalOrderId(), 'channel' => $order->getChannel()->getCode(), 'revenue_minor' => $revenue, 'cost_minor' => $cost, 'fees_minor' => $fees, 'margin_minor' => $margin, 'margin_bp' => $revenue > 0 ? intdiv($margin * 10000, $revenue) : null];
            foreach (['revenue_minor' => $revenue, 'cost_minor' => $cost, 'fees_minor' => $fees, 'margin_minor' => $margin] as $key => $value) {
                $sum[$key] += $value;
            }
        }

        return ['total' => $sum + ['margin_bp' => $sum['revenue_minor'] > 0 ? intdiv($sum['margin_minor'] * 10000, $sum['revenue_minor']) : null], 'orders' => $rows];
    }

    /** @return array<string, mixed> return rate per product (units back over units dispatched) and returns per reason */
    public function returns(\DateTimeImmutable $from, \DateTimeImmutable $to, string $currency): array
    {
        $dispatched = [];
        $returned = [];
        $reasons = [];
        foreach ($this->ordersIn($from, $to, $currency) as $order) {
            foreach ($this->shipments->findForOrder((int) $order->getSalesOrder()->getId()) as $shipment) {
                if ($this->movements->hasSource('sales_shipment', (int) $shipment->getId())) {
                    foreach ($shipment->getItems() as $line) {
                        $sku = (string) $this->products->find($line['product_id'])?->getSku();
                        $dispatched[$sku] = ($dispatched[$sku] ?? 0) + $line['quantity'];
                    }
                }
            }
            foreach ($this->returns->findBy(['order' => $order]) as $return) {
                if ($return->getStatus() === 'rejected') {
                    continue;
                }
                $reasons[$return->getReason()] = ($reasons[$return->getReason()] ?? 0) + 1;
                foreach ($return->getLines() as $line) {
                    $returned[$line['sku']] = ($returned[$line['sku']] ?? 0) + ($line['received'] ?? $line['quantity']);
                }
            }
        }
        ksort($dispatched);
        arsort($reasons);

        return [
            'by_product' => array_map(static fn (string $sku, int $units): array => ['sku' => $sku, 'dispatched' => $units, 'returned' => $returned[$sku] ?? 0, 'return_rate_bp' => $units > 0 ? intdiv(($returned[$sku] ?? 0) * 10000, $units) : 0], array_keys($dispatched), $dispatched),
            'by_reason' => array_map(static fn (string $reason, int $count): array => ['reason' => $reason, 'returns' => $count], array_keys($reasons), $reasons),
        ];
    }

    /**
     * Stock cover per product of the channel's warehouses: sellable units over the average units dispatched per day in
     * the last 30 days; slow movers have stock and no dispatch in the last 90 days.
     *
     * @return array<string, mixed>
     */
    public function stock(\App\Entity\SalesChannel $channel, \DateTimeImmutable $today): array
    {
        $warehouses = $this->reservations->warehousesOf($channel);
        $rows = [];
        foreach ($this->entityManager->getRepository(\App\Entity\ChannelListing::class)->findBy(['channel' => $channel]) as $listing) {
            foreach (array_keys($this->units->unitsOf($listing->getProduct())) as $productId) {
                if (isset($rows[$productId])) {
                    continue;
                }
                $product = $this->products->find($productId);
                $onHand = 0;
                $sellable = 0;
                foreach ($warehouses as $warehouse) {
                    $onHand += $this->entityManager->getRepository(StockMovement::class)->createQueryBuilder('movement')->select('COALESCE(SUM(movement.quantityDelta), 0)')->andWhere('movement.product = :product AND movement.warehouse = :warehouse')->setParameter('product', $product)->setParameter('warehouse', $warehouse)->getQuery()->getSingleScalarResult();
                    $sellable += max(0, $this->reservations->sellable($product, $warehouse));
                }
                $sold30 = $this->dispatchedSince($product, $warehouses, $today->modify('-30 days'));
                $sold90 = $this->dispatchedSince($product, $warehouses, $today->modify('-90 days'));
                $rows[$productId] = [
                    'sku' => $product->getSku(), 'on_hand' => (int) $onHand, 'sellable' => $sellable, 'dispatched_30_days' => $sold30,
                    'cover_days' => $sold30 > 0 ? intdiv($sellable * 30, $sold30) : null, 'slow_mover' => (int) $onHand > 0 && $sold90 === 0,
                ];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$a['cover_days'] ?? PHP_INT_MAX, $a['sku']] <=> [$b['cover_days'] ?? PHP_INT_MAX, $b['sku']]);

        return ['channel' => $channel->getCode(), 'warehouses' => array_map(static fn ($warehouse): string => $warehouse->getCode(), $warehouses), 'products' => $rows];
    }

    /**
     * VAT under the One-Stop Shop (and IOSS) by destination country and rate, from the orders' fixed totals, less the
     * credit notes issued on their invoices. Amounts are in euro minor units; orders in other currencies need converting
     * before filing and are listed apart.
     *
     * @return array<string, mixed>
     */
    public function oss(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = [];
        $foreign = 0;
        foreach (['EUR', 'GBP', 'USD'] as $currency) {
            foreach ($this->ordersIn($from, $to, $currency) as $order) {
                $totals = $order->getTotals();
                if ($totals === null || !in_array($totals['treatment'], ['oss', 'ioss'], true)) {
                    continue;
                }
                if ($currency !== 'EUR') {
                    ++$foreign;
                    continue;
                }
                $key = sprintf('%s|%s|%d', $totals['treatment'], $order->getShippingCountry(), $totals['rate_bp']);
                $rows[$key] ??= ['scheme' => $totals['treatment'], 'country' => $order->getShippingCountry(), 'tax_code' => $totals['tax_code'], 'rate_bp' => $totals['rate_bp'], 'orders' => 0, 'net_minor' => 0, 'tax_minor' => 0];
                ++$rows[$key]['orders'];
                $invoice = $this->invoicing->existing($order);
                $creditedNet = 0;
                $creditedTax = 0;
                foreach ($invoice === null ? [] : $this->creditNotes->forInvoice((int) $invoice->getId()) as $note) {
                    $creditedNet += $note->getNetMinor();
                    $creditedTax += $note->getTaxMinor();
                }
                $rows[$key]['net_minor'] += $totals['net_minor'] - $creditedNet;
                $rows[$key]['tax_minor'] += $totals['tax_minor'] - $creditedTax;
            }
        }
        ksort($rows);

        return ['period' => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')], 'rows' => array_values($rows), 'orders_in_other_currencies' => $foreign];
    }

    /**
     * What still needs attention between orders, invoices, payments and payouts.
     *
     * @return array<string, mixed>
     */
    public function reconciliation(\DateTimeImmutable $today): array
    {
        $paidNotInvoiced = [];
        $notSettled = [];
        foreach ($this->orders->findBy(['status' => 'open', 'paymentStatus' => 'paid']) as $order) {
            $invoice = $this->invoicing->existing($order);
            if ($invoice === null || $invoice->getStatus() === 'draft') {
                $paidNotInvoiced[] = ['order_id' => $order->getId(), 'external_order_id' => $order->getExternalOrderId(), 'invoice' => $invoice?->getInvoiceNumber()];
            }
        }
        $notPaidOut = [];
        $paidOut = [];
        foreach ($this->payoutLines->findAll() as $line) {
            if ($line->getKind() === 'charge' && $line->getPayment() !== null) {
                $paidOut[(int) $line->getPayment()->getId()] = true;
            }
        }
        foreach ($this->payments->findBy(['status' => ['captured', 'refunded', 'disputed']]) as $payment) {
            $invoice = $this->invoicing->existing($payment->getOrder());
            if ($invoice !== null && in_array($invoice->getStatus(), ['issued', 'partially_paid', 'paid'], true) && $payment->getSettledPayment() === null && $payment->netMinor() > 0) {
                $notSettled[] = ['payment_id' => $payment->getId(), 'order_id' => $payment->getOrder()->getId(), 'invoice' => $invoice->getInvoiceNumber()];
            }
            if ($payment->getProvider() === 'stripe' && !isset($paidOut[(int) $payment->getId()]) && $payment->getCapturedAt() !== null && $payment->getCapturedAt() < $today->modify('-7 days')) {
                $notPaidOut[] = ['payment_id' => $payment->getId(), 'order_id' => $payment->getOrder()->getId(), 'reference' => $payment->getProviderReference(), 'captured_at' => $payment->getCapturedAt()->format('Y-m-d')];
            }
        }
        $unmatched = array_map(static fn ($payout): array => ['payout_id' => $payout->getId(), 'reference' => $payout->getProviderReference(), 'arrival_date' => $payout->getArrivalDate()->format('Y-m-d'), 'amount_minor' => $payout->getAmountMinor()], $this->payouts->findBy(['bankLine' => null], ['arrivalDate' => 'ASC']));

        return [
            'reconciled' => $paidNotInvoiced === [] && $notSettled === [] && $notPaidOut === [] && $unmatched === [],
            'paid_orders_not_invoiced' => $paidNotInvoiced, 'payments_not_on_their_invoice' => $notSettled,
            'card_payments_not_paid_out' => $notPaidOut, 'payouts_not_in_the_bank' => $unmatched,
        ];
    }

    /** @return array{gross_minor: int, net_minor: int, tax_minor: int, discount_minor: int, shipping_minor: int} */
    private function figures(OnlineOrder $order): array
    {
        $totals = $order->getTotals();
        if ($totals === null) {
            return ['gross_minor' => $order->getTotalMinor(), 'net_minor' => $order->getTotalMinor(), 'tax_minor' => 0, 'discount_minor' => 0, 'shipping_minor' => 0];
        }

        return ['gross_minor' => $totals['gross_minor'], 'net_minor' => $totals['net_minor'], 'tax_minor' => $totals['tax_minor'], 'discount_minor' => $totals['discount_minor'], 'shipping_minor' => $totals['shipping']['gross_minor']];
    }

    private function creditedNet(OnlineOrder $order): int
    {
        $invoice = $this->invoicing->existing($order);

        return $invoice === null ? 0 : array_sum(array_map(static fn ($note): int => $note->getNetMinor(), $this->creditNotes->forInvoice((int) $invoice->getId())));
    }

    /** @param list<\App\Entity\Warehouse> $warehouses */
    private function dispatchedSince(\App\Entity\Product $product, array $warehouses, \DateTimeImmutable $since): int
    {
        return -(int) $this->entityManager->getRepository(StockMovement::class)->createQueryBuilder('movement')->select('COALESCE(SUM(movement.quantityDelta), 0)')
            ->andWhere('movement.product = :product')->andWhere('movement.warehouse IN (:warehouses)')->andWhere('movement.movementType = :type')->andWhere('movement.movedAt >= :since')
            ->setParameter('product', $product)->setParameter('warehouses', $warehouses)->setParameter('type', 'sales_shipment')->setParameter('since', $since)
            ->getQuery()->getSingleScalarResult();
    }
}
