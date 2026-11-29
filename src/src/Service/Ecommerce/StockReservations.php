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
use App\Service\Catalog\StockUnits;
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
        private readonly StockUnits $units,
        private readonly \App\Repository\ChannelWarehouseRepository $channelWarehouses,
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

    /** @return list<Warehouse> the channel's main warehouse, then its further active warehouses by priority */
    public function warehousesOf(\App\Entity\SalesChannel $channel): array
    {
        $warehouses = [$channel->getWarehouse()];
        foreach ($this->channelWarehouses->findBy(['channel' => $channel], ['priority' => 'ASC', 'id' => 'ASC']) as $extra) {
            if ($extra->getWarehouse()->isActive()) {
                $warehouses[] = $extra->getWarehouse();
            }
        }

        return $warehouses;
    }

    /** Sellable stock of the product over every warehouse of the channel. */
    public function sellableOnChannel(Product $product, \App\Entity\SalesChannel $channel): int
    {
        return array_sum(array_map(fn (Warehouse $warehouse): int => max(0, $this->sellable($product, $warehouse)), $this->warehousesOf($channel)));
    }

    /** @return array<int, int> quantity this order holds in the warehouse per product id */
    public function heldIn(OnlineOrder $order, Warehouse $warehouse): array
    {
        $held = [];
        foreach ($this->reservations->findBy(['order' => $order, 'status' => 'active', 'warehouse' => $warehouse]) as $reservation) {
            $id = (int) $reservation->getProduct()->getId();
            $held[$id] = ($held[$id] ?? 0) + $reservation->getQuantity();
        }

        return $held;
    }

    /**
     * Reserves what the open order still needs in its channel's warehouse, as far as stock allows. With $hold false it
     * only works out what could be reserved and what is short, under the same lock, without holding anything. Must run
     * inside a transaction.
     *
     * Stock is taken from the channel's warehouses in priority order: the main warehouse first.
     *
     * @return array{reserved: array<int, int>, short: array<int, int>, by_warehouse: array<string, array<int, int>>} quantities by product id
     */
    public function reserve(OnlineOrder $order, bool $hold = true): array
    {
        $warehouses = $this->warehousesOf($order->getChannel());
        // Lock in id order so that channels with different priorities never wait for each other in a circle.
        $byId = $warehouses;
        usort($byId, static fn (Warehouse $a, Warehouse $b): int => $a->getId() <=> $b->getId());
        foreach ($byId as $warehouse) {
            $this->entityManager->lock($warehouse, LockMode::PESSIMISTIC_WRITE);
        }
        $result = ['reserved' => [], 'short' => [], 'by_warehouse' => []];
        foreach ($this->outstanding($order) as $productId => $needed) {
            $product = $this->products->find($productId);
            if ($product === null || $needed < 1) {
                continue;
            }
            $left = $needed;
            foreach ($warehouses as $warehouse) {
                $free = max(0, $this->stock->onHand($product, $warehouse) - $this->reservations->reservedQuantity($productId, (int) $warehouse->getId()));
                $take = min($left, $free);
                if ($take > 0) {
                    if ($hold) {
                        $this->entityManager->persist(new StockReservation($order, $product, $warehouse, $take));
                    }
                    $result['reserved'][$productId] = ($result['reserved'][$productId] ?? 0) + $take;
                    $result['by_warehouse'][$warehouse->getCode()][$productId] = $take;
                    $left -= $take;
                }
                if ($left === 0) {
                    break;
                }
            }
            if ($left > 0) {
                $result['short'][$productId] = $left;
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

    /**
     * Lets unpaid orders' reservations made before $before lapse, so the stock is sellable again. Each is checked
     * again under the order lock (payment takes it) and the warehouse lock (dispatch takes it), in the order payment
     * takes them. Must run inside a transaction.
     *
     * @return array<int, array{order: OnlineOrder, reservations: list<StockReservation>}> by order id
     */
    public function expireUnpaid(\DateTimeImmutable $before): array
    {
        $expired = [];
        foreach ($this->reservations->findUnpaidHeldBefore($before) as $reservation) {
            $order = $reservation->getOrder();
            $this->entityManager->lock($order, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->lock($reservation->getWarehouse(), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($order);
            $this->entityManager->refresh($reservation);
            if (!$reservation->isActive() || $order->isCancelled() || $order->getPaymentStatus() !== 'pending') {
                continue;
            }
            $reservation->expire();
            $expired[(int) $order->getId()]['order'] = $order;
            $expired[(int) $order->getId()]['reservations'][] = $reservation;
        }

        return $expired;
    }

    /** Whether some of the order's stock was let go because it stayed unpaid. */
    public function hasExpired(OnlineOrder $order): bool
    {
        return $this->reservations->count(['order' => $order, 'status' => 'expired']) > 0;
    }

    /** Stock a dispatch of this shipment may use: on hand minus what is reserved for other orders. */
    public function availableForDispatch(Shipment $shipment, Product $product, Warehouse $warehouse): int
    {
        return $this->stock->onHand($product, $warehouse) - $this->reserved($product, $warehouse, $this->orderOf($shipment));
    }

    /**
     * Refuses a stock movement of $taken units that left less on hand than is reserved for online orders (other than
     * $for's own).
     * Call it after recording an outbound movement, inside its transaction: the movement took the warehouse lock that
     * reserving takes too, and the flush makes the movement count.
     */
    public function assertCovered(Product $product, Warehouse $warehouse, int $taken, ?OnlineOrder $for = null): void
    {
        $reserved = $this->reserved($product, $warehouse, $for);
        if ($reserved === 0) {
            return;
        }
        $this->entityManager->flush();
        $onHand = $this->stock->onHand($product, $warehouse);
        if ($onHand < $reserved) {
            throw new \DomainException(sprintf('%d of %s at %s are reserved for online orders; only %d can be taken.', $reserved, $product->getSku(), $warehouse->getCode(), max(0, $onHand + $taken - $reserved)));
        }
    }

    public function orderOf(Shipment $shipment): ?OnlineOrder
    {
        return $this->orders->findOneBy(['salesOrder' => $shipment->getSalesOrder()]);
    }

    /** Uses up the order's reservations for a dispatched shipment, from the dispatch warehouse first. */
    public function consume(Shipment $shipment, Warehouse $warehouse): ?OnlineOrder
    {
        $order = $this->orderOf($shipment);
        if ($order === null) {
            return null;
        }
        $held = $this->reservations->findBy(['order' => $order, 'status' => 'active'], ['id' => 'ASC']);
        usort($held, static fn (StockReservation $a, StockReservation $b): int => ($b->getWarehouse()->getId() === $warehouse->getId()) <=> ($a->getWarehouse()->getId() === $warehouse->getId()));
        foreach ($this->units->expand($shipment->getItems()) as $productId => $quantity) {
            $left = $quantity;
            foreach ($held as $reservation) {
                if ($left > 0 && $reservation->getProduct()->getId() === $productId) {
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
     * Stock quantity per product not yet dispatched and not held: what the order still waits for. Bundles count as
     * their components; digital goods need no stock.
     *
     * @return array<int, int>
     */
    public function outstanding(OnlineOrder $order): array
    {
        if ($order->isCancelled()) {
            return [];
        }
        $needed = $this->units->expand($order->getSalesOrder()->getItems());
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
            foreach ($this->units->expand($shipment->getItems()) as $productId => $quantity) {
                $dispatched[$productId] = ($dispatched[$productId] ?? 0) + $quantity;
            }
        }

        return $dispatched;
    }
}
