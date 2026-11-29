<?php

namespace App\Service\Ecommerce;

use App\Entity\ChannelListing;
use App\Entity\OnlineOrder;
use App\Entity\OnlineOrderEvent;
use App\Entity\SalesChannel;
use App\Repository\OnlineOrderEventRepository;
use App\Service\InvoiceMoney;
use App\Service\Module\ModuleGate;

/** JSON shapes of the e-commerce API; amounts are decimal strings. */
final class EcommercePresenter
{
    public function __construct(
        private readonly InvoiceMoney $money,
        private readonly StockReservations $reservations,
        private readonly OnlineOrderEventRepository $events,
        private readonly ModuleGate $modules,
        private readonly \App\Repository\InvoiceRepository $invoices,
        private readonly EcommerceEvents $ecommerceEvents,
    ) {
    }

    /** @return array<string, mixed> */
    public function channel(SalesChannel $channel): array
    {
        return [
            'id' => $channel->getId(), 'code' => $channel->getCode(), 'name' => $channel->getName(), 'kind' => $channel->getKind(),
            'currency' => $channel->getCurrency(), 'client_id' => $channel->getClient()->getId(), 'client_title' => $channel->getClient()->getTitle(),
            'warehouse_id' => $channel->getWarehouse()->getId(), 'warehouse_code' => $channel->getWarehouse()->getCode(),
            'allow_backorders' => $channel->allowsBackorders(), 'active' => $channel->isActive(), 'prices_include_tax' => $channel->pricesIncludeTax(), 'revenue_account_id' => $channel->getRevenueAccount()?->getId(),
        ];
    }

    /** @return array<string, mixed> */
    public function listing(ChannelListing $listing, bool $withStock = false): array
    {
        $product = $listing->getProduct();
        $data = [
            'channel_id' => $listing->getChannel()->getId(), 'product_id' => $product->getId(), 'sku' => $product->getSku(), 'name' => $product->getName(),
            'price' => $this->money->formatMinor($listing->getPriceMinor()), 'published' => $listing->isPublished(), 'safety_stock' => $listing->getSafetyStock(),
            'sale' => $listing->getSalePriceMinor() === null ? null : ['price' => $this->money->formatMinor($listing->getSalePriceMinor()), 'from' => $listing->getSaleFrom()?->format(\DateTimeInterface::ATOM), 'until' => $listing->getSaleUntil()?->format(\DateTimeInterface::ATOM)],
            'current_price' => $this->money->formatMinor($listing->priceAt(new \DateTimeImmutable())),
            'product_active' => $product->isActive(),
            'updated_at' => $listing->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
        if ($withStock) {
            // What the channel is told it can sell: free stock less the safety stock kept back for this channel.
            $data['sellable'] = $this->ecommerceEvents->sellable($listing);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function order(OnlineOrder $order): array
    {
        $salesOrder = $order->getSalesOrder();
        $outstanding = $this->reservations->outstanding($order);

        return [
            'id' => $order->getId(),
            'channel' => ['id' => $order->getChannel()->getId(), 'code' => $order->getChannel()->getCode(), 'name' => $order->getChannel()->getName()],
            'external_order_id' => $order->getExternalOrderId(),
            'sales_order_id' => $salesOrder->getId(),
            'order_number' => $salesOrder->getDocumentNumber(),
            'customer_id' => $order->getCustomer()?->getId(),
            'customer_type' => $order->getCustomer()?->isBusiness() ? 'business' : 'consumer',
            'customer_name' => $order->getCustomerName(),
            'customer_email' => $order->getCustomerEmail(),
            'shipping_address' => $order->getShippingAddress(),
            'shipping_country' => $order->getShippingCountry(),
            'billing_address' => $order->getBillingAddressData()?->toArray(),
            'bill_to' => $salesOrder->getClient()->getTitle(),
            'total' => $this->money->formatMinor($order->getTotalMinor()),
            'totals' => $this->totals($order),
            'currency' => $order->getCurrency(),
            'status' => $order->getStatus(),
            'payment_status' => $order->getPaymentStatus(),
            'payment_reference' => $order->getPaymentReference(),
            'paid_at' => $order->getPaidAt()?->format(\DateTimeInterface::ATOM),
            'fulfilment' => $salesOrder->getStatus(),
            'waiting_for_stock' => $outstanding !== [],
            // Unpaid, and its stock is held back until payment (by setting, or because its reservation expired).
            'stock_on_payment' => $outstanding !== [] && !$order->isCancelled() && $order->getPaymentStatus() === 'pending'
                && ($this->modules->setting('ecommerce', 'reserve_on_payment') === true || $this->reservations->hasExpired($order)),
            'delivered_at' => $order->getDeliveredAt()?->format(\DateTimeInterface::ATOM),
            'cancel_reason' => $order->getCancelReason(),
            'placed_at' => $order->getPlacedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed>|null amounts as decimal strings; null for orders imported before totals existed */
    private function totals(OnlineOrder $order): ?array
    {
        $totals = $order->getTotals();
        if ($totals === null) {
            return null;
        }
        $format = $this->money->formatMinor(...);

        return [
            'basis' => $totals['basis'], 'treatment' => $totals['treatment'], 'tax_code' => $totals['tax_code'], 'rate_bp' => $totals['rate_bp'], 'note' => $totals['note'],
            'discount' => $format($totals['discount_minor']), 'discount_code' => $totals['discount_code'] ?? null,
            'shipping_net' => $format($totals['shipping']['net_minor']), 'shipping_tax' => $format($totals['shipping']['tax_minor']), 'shipping_gross' => $format($totals['shipping']['gross_minor']),
            'net' => $format($totals['net_minor']), 'tax' => $format($totals['tax_minor']), 'gross' => $format($totals['gross_minor']),
        ];
    }

    /** @return array<string, string> */
    private function lineTotals(OnlineOrder $order, int $index): array
    {
        $line = $order->getTotals()['lines'][$index] ?? null;
        if ($line === null) {
            return [];
        }

        return ['charged' => $this->money->formatMinor($line['charged_minor']), 'discount' => $this->money->formatMinor($line['discount_minor']), 'net' => $this->money->formatMinor($line['net_minor']), 'tax' => $this->money->formatMinor($line['tax_minor']), 'gross' => $this->money->formatMinor($line['gross_minor'])];
    }

    /** @return array{id: int|null, number: string|null, status: string, total: string}|null */
    private function invoice(OnlineOrder $order): ?array
    {
        $invoice = $this->invoices->findOneBy(['salesOrder' => $order->getSalesOrder()]);

        return $invoice === null ? null : ['id' => $invoice->getId(), 'number' => $invoice->getInvoiceNumber(), 'status' => $invoice->getStatus(), 'total' => $this->money->formatMinor($invoice->getTotalMinor())];
    }

    /** @return array<string, mixed> the order with its lines (held and still outstanding stock) and its timeline */
    public function orderDetail(OnlineOrder $order): array
    {
        $held = $this->reservations->heldFor($order);
        $outstanding = $this->reservations->outstanding($order);

        return $this->order($order) + [
            'invoice' => $this->invoice($order),
            'lines' => array_map(fn (array $line, int $index): array => [
                'product_id' => $line['product_id'], 'sku' => $line['sku'], 'description' => $line['description'], 'quantity' => $line['quantity'],
                'unit_price' => $this->money->formatMinor($line['unit_price_minor']), 'line_total' => $this->money->formatMinor($line['line_total_minor']),
                'reserved' => $held[$line['product_id']] ?? 0, 'waiting' => $outstanding[$line['product_id']] ?? 0,
                'components' => $line['components'] ?? [],
            ] + $this->lineTotals($order, $index), $order->getSalesOrder()->getItems(), array_keys($order->getSalesOrder()->getItems())),
            'events' => array_map(static fn (OnlineOrderEvent $event): array => [
                'id' => $event->getId(), 'type' => $event->getType(), 'message' => $event->getMessage(), 'actor' => $event->getActor(), 'created_at' => $event->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ], $this->events->findBy(['order' => $order], ['id' => 'ASC'])),
        ];
    }
}
