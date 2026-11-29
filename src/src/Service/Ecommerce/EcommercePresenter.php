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
    ) {
    }

    /** @return array<string, mixed> */
    public function channel(SalesChannel $channel): array
    {
        return [
            'id' => $channel->getId(), 'code' => $channel->getCode(), 'name' => $channel->getName(), 'kind' => $channel->getKind(),
            'currency' => $channel->getCurrency(), 'client_id' => $channel->getClient()->getId(), 'client_title' => $channel->getClient()->getTitle(),
            'warehouse_id' => $channel->getWarehouse()->getId(), 'warehouse_code' => $channel->getWarehouse()->getCode(),
            'allow_backorders' => $channel->allowsBackorders(), 'active' => $channel->isActive(),
        ];
    }

    /** @return array<string, mixed> */
    public function listing(ChannelListing $listing, bool $withStock = false): array
    {
        $product = $listing->getProduct();
        $data = [
            'channel_id' => $listing->getChannel()->getId(), 'product_id' => $product->getId(), 'sku' => $product->getSku(), 'name' => $product->getName(),
            'price' => $this->money->formatMinor($listing->getPriceMinor()), 'published' => $listing->isPublished(), 'safety_stock' => $listing->getSafetyStock(), 'product_active' => $product->isActive(),
            'updated_at' => $listing->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
        if ($withStock) {
            // What the channel is told it can sell: free stock less the safety stock kept back for this channel.
            $data['sellable'] = max(0, $this->reservations->sellable($product, $listing->getChannel()->getWarehouse()) - $listing->getSafetyStock());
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
            'customer_name' => $order->getCustomerName(),
            'customer_email' => $order->getCustomerEmail(),
            'shipping_address' => $order->getShippingAddress(),
            'total' => $this->money->formatMinor($order->getTotalMinor()),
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

    /** @return array<string, mixed> the order with its lines (held and still outstanding stock) and its timeline */
    public function orderDetail(OnlineOrder $order): array
    {
        $held = $this->reservations->heldFor($order);
        $outstanding = $this->reservations->outstanding($order);

        return $this->order($order) + [
            'lines' => array_map(fn (array $line): array => [
                'product_id' => $line['product_id'], 'sku' => $line['sku'], 'description' => $line['description'], 'quantity' => $line['quantity'],
                'unit_price' => $this->money->formatMinor($line['unit_price_minor']), 'line_total' => $this->money->formatMinor($line['line_total_minor']),
                'reserved' => $held[$line['product_id']] ?? 0, 'waiting' => $outstanding[$line['product_id']] ?? 0,
            ], $order->getSalesOrder()->getItems()),
            'events' => array_map(static fn (OnlineOrderEvent $event): array => [
                'id' => $event->getId(), 'type' => $event->getType(), 'message' => $event->getMessage(), 'actor' => $event->getActor(), 'created_at' => $event->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ], $this->events->findBy(['order' => $order], ['id' => 'ASC'])),
        ];
    }
}
