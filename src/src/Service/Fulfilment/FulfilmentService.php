<?php

namespace App\Service\Fulfilment;

use App\Entity\OnlineOrder;
use App\Entity\PickList;
use App\Entity\Product;
use App\Entity\SalesDocument;
use App\Entity\Shipment;
use App\Entity\Warehouse;
use App\Repository\OnlineOrderRepository;
use App\Repository\PickListRepository;
use App\Repository\ProductRepository;
use App\Repository\SalesDocumentRepository;
use App\Service\Catalog\StockUnits;
use App\Service\Ecommerce\EcommerceEvents;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\Ecommerce\StockReservations;
use App\Service\Sales\SalesDispatch;
use App\Service\Sales\ShipmentRecorder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Warehouse work (module fulfilment): the queue of orders ready to ship from a warehouse, batch pick lists (products
 * to take from the shelves, bundles as their components), packing with scan checks (every scanned barcode or SKU
 * must belong to the order and not exceed what is left), and shipping: the shipment is recorded, its stock dispatched
 * from the warehouse and the parcel booked with the carrier in one step; the tracking goes to the channel.
 */
final class FulfilmentService
{
    public function __construct(
        private readonly SalesDocumentRepository $salesOrders,
        private readonly OnlineOrderRepository $onlineOrders,
        private readonly PickListRepository $pickLists,
        private readonly ProductRepository $products,
        private readonly StockUnits $units,
        private readonly StockReservations $reservations,
        private readonly ShipmentRecorder $recorder,
        private readonly SalesDispatch $dispatch,
        private readonly CarrierRegistry $carriers,
        private readonly EcommerceEvents $events,
        private readonly OnlineOrderService $onlineOrderService,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Orders that can be packed in the warehouse now: open sales orders with something unshipped; online orders only
     * once paid and with stock held in this warehouse. Oldest first.
     *
     * @return list<array{order: SalesDocument, online: ?OnlineOrder, lines: list<array{product_id: int, sku: string, description: string, quantity: int}>}>
     */
    public function queue(Warehouse $warehouse): array
    {
        $queue = [];
        foreach ($this->salesOrders->findBy(['type' => 'sales_order', 'status' => ['open', 'partially_shipped']], ['createdAt' => 'ASC', 'id' => 'ASC'], 500) as $order) {
            $online = $this->onlineOrders->findOneBy(['salesOrder' => $order]);
            if ($online !== null && ($online->isCancelled() || $online->getPaymentStatus() !== 'paid' || $this->reservations->heldIn($online, $warehouse) === [])) {
                continue;
            }
            $lines = $this->openLines($order);
            if ($lines !== []) {
                $queue[] = ['order' => $order, 'online' => $online, 'lines' => $lines];
            }
        }

        return $queue;
    }

    /** @param list<mixed> $orderIds */
    public function createPickList(Warehouse $warehouse, array $orderIds, string $actor): PickList
    {
        $orders = [];
        foreach (array_values(array_unique(array_filter($orderIds, 'is_int'))) as $id) {
            $order = $this->salesOrders->find($id);
            if ($order === null || $order->getType() !== 'sales_order' || $this->openLines($order) === []) {
                throw EcommerceRefused::invalid(sprintf('Sales order %d has nothing left to ship.', $id));
            }
            foreach ($this->pickLists->findBy(['warehouse' => $warehouse, 'status' => ['open', 'picked']]) as $existing) {
                if (in_array($id, $existing->getOrderIds(), true)) {
                    throw new EcommerceRefused(sprintf('Order %s is on pick list %d already.', $order->getDocumentNumber(), $existing->getId()));
                }
            }
            $orders[] = $order;
        }
        $totals = [];
        foreach ($orders as $order) {
            foreach ($this->units->expand(array_map(fn (array $line): array => $line + $this->componentsOf($order, $line['product_id']), $this->openLines($order))) as $productId => $quantity) {
                $totals[$productId] = ($totals[$productId] ?? 0) + $quantity;
            }
        }
        ksort($totals);
        $lines = [];
        foreach ($totals as $productId => $quantity) {
            $product = $this->products->find($productId);
            $lines[] = ['product_id' => $productId, 'sku' => (string) $product?->getSku(), 'name' => (string) $product?->getName(), 'barcode' => $product?->getBarcode(), 'quantity' => $quantity, 'picked' => 0];
        }
        $list = EcommerceRefused::guard(static fn (): PickList => new PickList($warehouse, array_map(static fn (SalesDocument $order): int => (int) $order->getId(), $orders), $lines, $actor));
        $this->entityManager->persist($list);
        $this->entityManager->flush();

        return $list;
    }

    /** @param array<mixed> $picked quantity per product id (missing: all of it) */
    public function picked(PickList $list, array $picked, string $actor): PickList
    {
        $clean = [];
        foreach ($picked as $productId => $quantity) {
            $clean[(int) $productId] = $quantity;
        }
        EcommerceRefused::guard(static fn (): PickList => $list->picked($clean, $actor));
        $this->entityManager->flush();

        return $list;
    }

    /**
     * Which open line a scanned barcode or SKU belongs to, given what was scanned for the parcel already.
     *
     * @param list<string> $scanned codes scanned before
     * @return array{product_id: int, sku: string, scanned: int, quantity: int}
     */
    public function scan(SalesDocument $order, string $code, array $scanned = []): array
    {
        $counts = $this->count($order, [...$scanned, $code]);
        $product = $this->productFor($code);
        $line = null;
        foreach ($this->openLines($order) as $open) {
            if ($product !== null && $open['product_id'] === $product->getId()) {
                $line = $open;
            }
        }
        if ($line === null) {
            throw new EcommerceRefused(sprintf('%s is not on this order.', $code));
        }
        if ($counts[$line['product_id']] > $line['quantity']) {
            throw new EcommerceRefused(sprintf('All %d × %s are packed already.', $line['quantity'], $line['sku']));
        }

        return ['product_id' => $line['product_id'], 'sku' => $line['sku'], 'scanned' => $counts[$line['product_id']], 'quantity' => $line['quantity']];
    }

    /**
     * Packs and ships: the scanned codes become the shipment lines (checked again), the shipment is recorded and
     * dispatched from the warehouse, and the parcel is booked with the carrier.
     *
     * @param list<mixed> $scans barcodes or SKUs, one per unit
     * @param array<string, mixed> $parcel carrier, tracking_number, tracking_url, weight_grams, length_mm, width_mm, height_mm
     */
    public function pack(SalesDocument $order, Warehouse $warehouse, array $scans, array $parcel, string $actor): Shipment
    {
        $codes = array_values(array_filter($scans, static fn (mixed $code): bool => is_string($code) && trim($code) !== ''));
        if ($codes === [] || count($codes) > 5000) {
            throw EcommerceRefused::invalid('Scan the items of the parcel (1 to 5000 scans).');
        }
        $open = [];
        foreach ($this->openLines($order) as $line) {
            $open[$line['product_id']] = $line['quantity'];
        }
        $counts = $this->count($order, $codes);
        foreach ($counts as $productId => $quantity) {
            if (!isset($open[$productId]) || $quantity > $open[$productId]) {
                throw new EcommerceRefused(sprintf('The scans hold more of %s than the order has left to ship.', $this->products->find($productId)?->getSku() ?? '#'.$productId));
            }
        }
        $carrier = EcommerceRefused::guard(fn (): Carrier => $this->carriers->get(is_string($parcel['carrier'] ?? null) ? $parcel['carrier'] : 'manual'));
        $measure = static fn (string $key): ?int => is_int($parcel[$key] ?? null) ? $parcel[$key] : null;
        $dimensions = array_filter(['length' => $measure('length_mm'), 'width' => $measure('width_mm'), 'height' => $measure('height_mm')], static fn (?int $value): bool => $value !== null);
        $tracking = $carrier->book($order, ['weight_grams' => $measure('weight_grams'), 'dimensions' => $dimensions], $parcel);

        return $this->entityManager->wrapInTransaction(function () use ($order, $warehouse, $counts, $carrier, $tracking, $measure, $dimensions, $actor): Shipment {
            $lines = [];
            foreach ($counts as $productId => $quantity) {
                $lines[] = ['product_id' => $productId, 'quantity' => $quantity];
            }
            $parcelData = ['carrier' => $carrier->code(), 'tracking_number' => $tracking['tracking_number'], 'tracking_url' => $tracking['tracking_url'], 'weight_grams' => $measure('weight_grams'), 'dimensions' => $dimensions];
            try {
                $shipment = $this->recorder->record($order, $lines, new \DateTimeImmutable('today'), sprintf('PKG-%s-%d', $order->getDocumentNumber(), count($this->entityManager->getRepository(Shipment::class)->findBy(['salesOrder' => $order])) + 1), $actor, $parcelData);
                if ($this->units->expand($shipment->getItems()) !== []) {
                    $this->dispatch->dispatch($shipment, $warehouse, new \DateTimeImmutable('today'), $actor);
                }
            } catch (\InvalidArgumentException $exception) {
                throw EcommerceRefused::invalid($exception->getMessage());
            } catch (\DomainException $exception) {
                throw new EcommerceRefused($exception->getMessage());
            }
            $this->tracked($order, $shipment);
            $this->closeFinishedPickLists($order);
            $this->entityManager->flush();

            return $shipment;
        });
    }

    /** Tells the channel how to follow the parcel. */
    public function tracked(SalesDocument $order, Shipment $shipment): void
    {
        $online = $this->onlineOrders->findOneBy(['salesOrder' => $order]);
        if ($online === null) {
            return;
        }
        $this->events->publish($online->getChannel(), 'shipment.tracking', [
            'order_id' => $online->getId(), 'external_order_id' => $online->getExternalOrderId(), 'order_number' => $order->getDocumentNumber(),
            'shipment' => $shipment->getReference(), 'carrier' => $shipment->getCarrier(), 'tracking_number' => $shipment->getTrackingNumber(), 'tracking_url' => $shipment->getTrackingUrl(),
            'lines' => array_map(static fn (array $line): array => ['quantity' => $line['quantity'], 'description' => $line['description']], $shipment->getItems()),
        ]);
    }

    /** @return list<array{product_id: int, sku: string, description: string, quantity: int, barcode?: ?string}> what is left to ship */
    public function openLines(SalesDocument $order): array
    {
        $left = $this->recorder->unshipped($order);
        $lines = [];
        foreach ($order->getItems() as $line) {
            if (($left[$line['product_id']] ?? 0) > 0) {
                $lines[] = ['product_id' => $line['product_id'], 'sku' => $line['sku'], 'description' => $line['description'], 'quantity' => $left[$line['product_id']], 'barcode' => $this->products->find($line['product_id'])?->getBarcode()];
            }
        }

        return $lines;
    }

    private function closeFinishedPickLists(SalesDocument $order): void
    {
        foreach ($this->pickLists->findBy(['status' => ['open', 'picked']]) as $list) {
            if (in_array($order->getId(), $list->getOrderIds(), true)) {
                $finished = true;
                foreach ($list->getOrderIds() as $id) {
                    $member = $this->salesOrders->find($id);
                    $finished = $finished && ($member === null || $this->openLines($member) === []);
                }
                if ($finished) {
                    $list->close();
                }
            }
        }
    }

    /** @return array{components?: list<array{product_id: int, quantity: int}>} */
    private function componentsOf(SalesDocument $order, int $productId): array
    {
        foreach ($order->getItems() as $line) {
            if ($line['product_id'] === $productId && isset($line['components'])) {
                return ['components' => $line['components']];
            }
        }

        return [];
    }

    /**
     * @param list<string> $codes
     * @return array<int, int> scans per product id
     */
    private function count(SalesDocument $order, array $codes): array
    {
        $counts = [];
        foreach ($codes as $code) {
            $product = $this->productFor($code);
            if ($product === null) {
                throw new EcommerceRefused(sprintf('%s is not a known barcode or SKU.', trim($code)));
            }
            $counts[(int) $product->getId()] = ($counts[(int) $product->getId()] ?? 0) + 1;
        }

        return $counts;
    }

    private function productFor(string $code): ?Product
    {
        $code = trim($code);

        return $code === '' ? null : ($this->products->findOneBy(['barcode' => $code]) ?? $this->products->findOneBy(['sku' => $code]));
    }
}
