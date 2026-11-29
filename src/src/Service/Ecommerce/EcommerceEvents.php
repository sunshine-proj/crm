<?php

namespace App\Service\Ecommerce;

use App\Entity\ChannelListing;
use App\Entity\OnlineOrder;
use App\Entity\OutboxMessage;
use App\Entity\SalesChannel;
use App\Repository\ChannelListingRepository;
use App\Repository\SalesChannelRepository;
use App\Repository\WebhookEndpointRepository;
use App\Service\Catalog\StockUnits;
use App\Service\InvoiceMoney;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Publishes channel events into the outbox, in the caller's transaction, for every active endpoint that subscribes to
 * them: order events (with what a shop needs to notify its customer), stock changes of the products an order touched
 * on every channel selling from that warehouse, and price changes. Nothing is sent here; `app:outbox:dispatch` does.
 */
final class EcommerceEvents
{
    /** Order timeline types that a shop is told about. */
    public const ORDER_EVENTS = ['imported' => 'order.created', 'paid' => 'order.paid', 'cancelled' => 'order.cancelled', 'shipped' => 'order.shipped', 'dispatched' => 'order.dispatched', 'delivered' => 'order.delivered'];
    /** Order timeline types after which stock levels may have changed. */
    private const STOCK_EVENTS = ['reserved', 'cancelled', 'dispatched', 'reservation_expired'];

    public function __construct(
        private readonly WebhookEndpointRepository $endpoints,
        private readonly SalesChannelRepository $channels,
        private readonly ChannelListingRepository $listings,
        private readonly StockReservations $reservations,
        private readonly StockUnits $units,
        private readonly \App\Repository\ChannelWarehouseRepository $channelWarehouses,
        private readonly \App\Repository\FulfilmentPartnerRepository $partners,
        private readonly \App\Repository\OutboxMessageRepository $outbox,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function publish(SalesChannel $channel, string $event, array $payload): int
    {
        $count = 0;
        foreach ($this->endpoints->findBy(['channel' => $channel, 'active' => true]) as $endpoint) {
            if ($endpoint->wants($event)) {
                $this->entityManager->persist(new OutboxMessage($endpoint, $event, ['event' => $event, 'channel' => $channel->getCode(), 'occurred_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM), 'data' => $payload]));
                ++$count;
            }
        }

        return $count;
    }

    /** Called for every order timeline entry. */
    public function orderEvent(OnlineOrder $order, string $type): void
    {
        if (isset(self::ORDER_EVENTS[$type])) {
            $this->publish($order->getChannel(), self::ORDER_EVENTS[$type], $this->orderPayload($order));
        }
        if (in_array($type, self::STOCK_EVENTS, true)) {
            foreach ($this->reservations->warehousesOf($order->getChannel()) as $warehouse) {
                $this->stockChanged(array_keys($this->units->expand($order->getSalesOrder()->getItems())), $warehouse->getId());
            }
        }
        if (in_array($type, ['paid', 'reserved'], true) && $order->getPaymentStatus() === 'paid') {
            $this->requestPartnerFulfilment($order);
        }
    }

    /**
     * Sellable stock of these products on every channel that sells them from the warehouse.
     *
     * @param list<int> $productIds
     */
    public function stockChanged(array $productIds, ?int $warehouseId): void
    {
        if ($productIds === [] || $warehouseId === null) {
            return;
        }
        $this->entityManager->flush();
        $channels = $this->channels->findBy(['warehouse' => $warehouseId, 'active' => true]);
        foreach ($this->channelWarehouses->findBy(['warehouse' => $warehouseId]) as $extra) {
            if ($extra->getChannel()->isActive() && !in_array($extra->getChannel(), $channels, true)) {
                $channels[] = $extra->getChannel();
            }
        }
        foreach ($channels as $channel) {
            $items = [];
            foreach ($this->listings->findBy(['channel' => $channel, 'published' => true]) as $listing) {
                $affected = array_intersect(array_keys($this->units->unitsOf($listing->getProduct())), $productIds) !== [] || in_array($listing->getProduct()->getId(), $productIds, true);
                if ($affected) {
                    $items[] = ['sku' => $listing->getProduct()->getSku(), 'sellable' => $this->sellable($listing)];
                }
            }
            if ($items !== []) {
                $this->publish($channel, 'stock.changed', ['items' => $items]);
            }
        }
    }

    public function priceChanged(ChannelListing $listing): void
    {
        $now = new \DateTimeImmutable();
        $this->publish($listing->getChannel(), 'price.changed', ['items' => [[
            'sku' => $listing->getProduct()->getSku(), 'published' => $listing->isPublished(), 'price' => $this->money->formatMinor($listing->getPriceMinor()),
            'current_price' => $this->money->formatMinor($listing->priceAt($now)), 'currency' => $listing->getChannel()->getCurrency(), 'prices_include_tax' => $listing->getChannel()->pricesIncludeTax(),
        ]]]);
    }

    /** Full availability and prices of the channel, for a connector to resynchronize. */
    public function fullSync(SalesChannel $channel): int
    {
        $stock = [];
        $prices = [];
        $now = new \DateTimeImmutable();
        foreach ($this->listings->findBy(['channel' => $channel], ['id' => 'ASC']) as $listing) {
            $stock[] = ['sku' => $listing->getProduct()->getSku(), 'sellable' => $listing->isPublished() ? $this->sellable($listing) : 0];
            $prices[] = ['sku' => $listing->getProduct()->getSku(), 'published' => $listing->isPublished(), 'price' => $this->money->formatMinor($listing->getPriceMinor()), 'current_price' => $this->money->formatMinor($listing->priceAt($now)), 'currency' => $channel->getCurrency(), 'prices_include_tax' => $channel->pricesIncludeTax()];
        }

        return $this->publish($channel, 'stock.changed', ['items' => $stock, 'full' => true]) + $this->publish($channel, 'price.changed', ['items' => $prices, 'full' => true]);
    }

    public function sellable(ChannelListing $listing): int
    {
        $product = $listing->getProduct();
        $channel = $listing->getChannel();
        $units = $this->units->unitsOf($product);
        if ($units === []) {
            return $product->isDigital() ? 999999 : 0;
        }
        // A bundle can be sold as often as its scarcest component allows.
        $possible = PHP_INT_MAX;
        foreach ($units as $productId => $perUnit) {
            $component = $productId === $product->getId() ? $product : $this->entityManager->find(\App\Entity\Product::class, $productId);
            $possible = min($possible, intdiv($component === null ? 0 : $this->reservations->sellableOnChannel($component, $channel), $perUnit));
        }

        return max(0, $possible - $listing->getSafetyStock());
    }

    /**
     * Sends a paid order's stock held in a partner-run warehouse (3PL or dropship) to that partner, once per partner
     * and order, with what it needs to ship: lines, shipping address and who to deliver to.
     */
    public function requestPartnerFulfilment(OnlineOrder $order): void
    {
        foreach ($this->reservations->warehousesOf($order->getChannel()) as $warehouse) {
            $partner = $this->partners->findOneBy(['warehouse' => $warehouse, 'active' => true]);
            $held = $partner === null ? [] : $this->reservations->heldIn($order, $warehouse);
            $key = $partner === null ? '' : sprintf('partner:%d:order:%d', $partner->getId(), $order->getId());
            if ($held === [] || $this->outbox->count(['dedupeKey' => $key]) > 0) {
                continue;
            }
            $this->entityManager->flush();
            $lines = [];
            foreach ($held as $productId => $quantity) {
                $product = $this->entityManager->find(\App\Entity\Product::class, $productId);
                $lines[] = ['sku' => $product?->getSku(), 'name' => $product?->getName(), 'quantity' => $quantity, 'weight_grams' => $product?->getWeightGrams(), 'hs_code' => $product?->getHsCode(), 'origin_country' => $product?->getOriginCountry()];
            }
            $message = new OutboxMessage($partner, 'fulfilment.requested', ['event' => 'fulfilment.requested', 'occurred_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM), 'data' => [
                'order_number' => $order->getSalesOrder()->getDocumentNumber(), 'channel' => $order->getChannel()->getCode(), 'external_order_id' => $order->getExternalOrderId(),
                'ship_to' => ['name' => $order->getCustomerName(), 'address' => $order->getShippingAddressData()?->toArray(), 'address_text' => $order->getShippingAddress(), 'phone' => $order->getCustomer()?->getPhone()],
                'lines' => $lines,
            ]]);
            $message->dedupe($key);
            $this->entityManager->persist($message);
        }
    }

    /** @return array<string, mixed> */
    public function orderPayload(OnlineOrder $order): array
    {
        $totals = $order->getTotals();

        return [
            'order_id' => $order->getId(), 'external_order_id' => $order->getExternalOrderId(), 'order_number' => $order->getSalesOrder()->getDocumentNumber(),
            'status' => $order->getStatus(), 'payment_status' => $order->getPaymentStatus(), 'fulfilment' => $order->getSalesOrder()->getStatus(),
            'delivered_at' => $order->getDeliveredAt()?->format(\DateTimeInterface::ATOM),
            // The shop sends the customer's emails, so it gets who to write to; addresses stay here.
            'customer' => ['name' => $order->getCustomerName(), 'email' => $order->getCustomerEmail()],
            'currency' => $order->getCurrency(), 'total' => $this->money->formatMinor($order->getTotalMinor()),
            'tax' => $totals === null ? null : $this->money->formatMinor($totals['tax_minor']),
            'lines' => array_map(static fn (array $line): array => ['sku' => $line['sku'], 'quantity' => $line['quantity']], $order->getSalesOrder()->getItems()),
        ];
    }
}
