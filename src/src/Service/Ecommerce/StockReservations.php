<?php

namespace App\Service\Ecommerce;

use App\Entity\OnlineOrder;
use App\Entity\Product;
use App\Entity\Shipment;
use App\Entity\StockReservation;
use App\Entity\Warehouse;
use App\Repository\OnlineOrderRepository;
use App\Repository\ProductRepository;
use App\Repository\StockMovementRepository;
use App\Repository\StockReservationRepository;
use App\Service\Module\ModuleGate;
use App\Service\StockLedger;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Stock held for online orders. Sellable stock is on hand minus active reservations. Reserving locks the warehouse
 * row, the same lock stock movements take, so concurrent orders and dispatches never promise the same unit twice.
 * Reservations only count while the e-commerce module is on, so switching it off never blocks other dispatches.
 */
final class StockReservations
{
    public function __construct(
        private readonly StockReservationRepository $reservations,
        private readonly StockMovementRepository $movements,
        private readonly StockLedger $stock,
        private readonly OnlineOrderRepository $orders,
        private readonly ProductRepository $products,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function reserved(Product $product, Warehouse $warehouse, ?OnlineOrder $except = null): int
    {
        if (!$this->modules->isEnabled('ecommerce')) {
            return 0;
        }

        return $this->reservations->reservedQuantity((int) $product->getId(), (int) $warehouse->getId(), $except?->getId());
    }

    public function sellable(Product $product, Warehouse $warehouse): int
    {
        return $this->stock->onHand($product, $warehouse) - $this->reserved($product, $warehouse);
    }

    /**
     * Reserves what the open order still needs in its channel's warehouse, as far as stock allows. Must run inside a
     * transaction.
     *
     * @return array{reserved: array<int, int>, short: array<int, int>} quantities by product id
     */
    public function reserve(OnlineOrder $order): array
    {
        $warehouse = $order->getChannel()->getWarehouse();
        $this->entityManager->lock($warehouse, LockMode::PESSIMISTIC_WRITE);
        $result = ['reserved' => [], 'short' => []];
        foreach ($this->outstanding($order) as $productId => $needed) {
            $product = $this->products->find($productId);
            if ($product === null || $needed < 1) {
                continue;
            }
            $free = max(0, $this->stock->onHand($product, $warehouse) - $this->reservations->reservedQuantity($productId, (int) $warehouse->getId()));
            $take = min($needed, $free);
            if ($take > 0) {
                $this->entityManager->persist(new StockReservation($order, $product, $warehouse, $take));
                $result['reserved'][$productId] = $take;
            }
            if ($needed > $take) {
                $result['short'][$productId] = $needed - $take;
            }
        }
        $this->entityManager->flush();

        return $result;
    }

    public function release(OnlineOrder $order): void
    {
        foreach ($this->reservations->findBy(['order' => $order, 'status' => 'active']) as $reservation) {
            $reservation->release();
        }
    }

    /** Stock a dispatch of this shipment may use: on hand minus what is reserved for other orders. */
    public function availableForDispatch(Shipment $shipment, Product $product, Warehouse $warehouse): int
    {
        $order = $this->orders->findOneBy(['salesOrder' => $shipment->getSalesOrder()]);

        return $this->stock->onHand($product, $warehouse) - $this->reserved($product, $warehouse, $order);
    }

    /** Uses up the order's reservations for a dispatched shipment, from the dispatch warehouse first. */
    public function consume(Shipment $shipment, Warehouse $warehouse): ?OnlineOrder
    {
        $order = $this->orders->findOneBy(['salesOrder' => $shipment->getSalesOrder()]);
        if ($order === null) {
            return null;
        }
        $held = $this->reservations->findBy(['order' => $order, 'status' => 'active'], ['id' => 'ASC']);
        usort($held, static fn (StockReservation $a, StockReservation $b): int => ($b->getWarehouse()->getId() === $warehouse->getId()) <=> ($a->getWarehouse()->getId() === $warehouse->getId()));
        foreach ($shipment->getItems() as $line) {
            $left = $line['quantity'];
            foreach ($held as $reservation) {
                if ($left > 0 && $reservation->getProduct()->getId() === $line['product_id']) {
                    $left -= $reservation->consume($left);
                }
            }
        }

        return $order;
    }

    /** @return array<int, int> quantity still held per product id */
    public function heldFor(OnlineOrder $order): array
    {
        $held = [];
        foreach ($this->reservations->findBy(['order' => $order, 'status' => 'active']) as $reservation) {
            $id = (int) $reservation->getProduct()->getId();
            $held[$id] = ($held[$id] ?? 0) + $reservation->getQuantity();
        }

        return $held;
    }

    /**
     * Quantity per product not yet dispatched and not held: what the order still waits for.
     *
     * @return array<int, int>
     */
    public function outstanding(OnlineOrder $order): array
    {
        if ($order->isCancelled()) {
            return [];
        }
        $needed = [];
        foreach ($order->getSalesOrder()->getItems() as $line) {
            $needed[$line['product_id']] = ($needed[$line['product_id']] ?? 0) + $line['quantity'];
        }
        foreach ($this->dispatched($order) as $productId => $quantity) {
            $needed[$productId] = ($needed[$productId] ?? 0) - $quantity;
        }
        foreach ($this->heldFor($order) as $productId => $quantity) {
            $needed[$productId] = ($needed[$productId] ?? 0) - $quantity;
        }

        return array_filter($needed, static fn (int $quantity): bool => $quantity > 0);
    }

    /** @return array<int, int> dispatched quantity per product id */
    private function dispatched(OnlineOrder $order): array
    {
        $dispatched = [];
        foreach ($this->entityManager->getRepository(Shipment::class)->findBy(['salesOrder' => $order->getSalesOrder()]) as $shipment) {
            if (!$this->movements->hasSource('sales_shipment', (int) $shipment->getId())) {
                continue;
            }
            foreach ($shipment->getItems() as $line) {
                $dispatched[$line['product_id']] = ($dispatched[$line['product_id']] ?? 0) + $line['quantity'];
            }
        }

        return $dispatched;
    }
}
