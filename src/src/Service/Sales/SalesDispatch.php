<?php

namespace App\Service\Sales;

use App\Entity\Shipment;
use App\Entity\Warehouse;
use App\Repository\ProductRepository;
use App\Repository\StockMovementRepository;
use App\Service\Catalog\StockUnits;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\Ecommerce\StockReservations;
use App\Service\InventoryValuationService;
use App\Service\StockLedger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Takes a sales shipment's stock out of a warehouse: bundles as their components, digital goods not at all, never
 * stock reserved for other online orders (checked again under the warehouse lock), valued when valuation is on, and
 * using up the online order's own reservation. Used by the inventory dispatch and the packing station.
 */
final class SalesDispatch
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly StockMovementRepository $movements,
        private readonly StockUnits $units,
        private readonly StockReservations $reservations,
        private readonly StockLedger $stock,
        private readonly InventoryValuationService $valuation,
        private readonly OnlineOrderService $onlineOrders,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function isDispatched(Shipment $shipment): bool
    {
        return $this->movements->hasSource('sales_shipment', (int) $shipment->getId());
    }

    /**
     * @throws \DomainException when the shipment cannot leave this warehouse (409)
     * @throws \InvalidArgumentException when the warehouse is not active (400)
     */
    public function dispatch(Shipment $shipment, Warehouse $warehouse, \DateTimeImmutable $movedAt, string $actor): void
    {
        if ($this->isDispatched($shipment)) {
            throw new \DomainException('This shipment has already been dispatched from inventory.');
        }
        if (!$warehouse->isActive()) {
            throw new \InvalidArgumentException('An active warehouse is required.');
        }
        $short = 'Warehouse stock is insufficient for this shipment (stock reserved for online orders does not count).';
        foreach ($shipment->getItems() as $line) {
            if (!is_int($line['quantity']) || $line['quantity'] < 1) {
                throw new \DomainException($short);
            }
        }
        $lines = [];
        foreach ($this->units->expand($shipment->getItems()) as $productId => $quantity) {
            $product = $this->products->find($productId);
            if ($product === null || $this->reservations->availableForDispatch($shipment, $product, $warehouse) < $quantity) {
                throw new \DomainException($short);
            }
            $lines[] = [$product, $quantity];
        }
        if ($lines === []) {
            throw new \DomainException('This shipment holds digital goods only; no stock leaves a warehouse.');
        }
        try {
            $this->entityManager->wrapInTransaction(function () use ($lines, $warehouse, $movedAt, $shipment, $actor): void {
                foreach ($lines as [$product, $quantity]) {
                    $this->stock->record($product, $warehouse, 'sales_shipment', -$quantity, 'sales_shipment', $shipment->getId(), $movedAt, $product->getName());
                    // Re-check under the warehouse lock that record() took: reservations may have changed meanwhile.
                    $this->reservations->assertCovered($product, $warehouse, $quantity, $this->reservations->orderOf($shipment));
                    if ($this->valuation->isEnabled()) {
                        $this->entityManager->flush();
                        $this->valuation->recordDispatch((int) $shipment->getId(), $product, $warehouse, $quantity, $movedAt);
                    }
                }
                $online = $this->reservations->consume($shipment, $warehouse);
                if ($online !== null) {
                    $this->onlineOrders->event($online, 'dispatched', sprintf('Shipment %s dispatched from %s.', $shipment->getReference() ?? '#'.$shipment->getId(), $warehouse->getCode()), $actor);
                }
                $this->entityManager->flush();
            });
        } catch (\OverflowException|UniqueConstraintViolationException $exception) {
            throw new \DomainException($exception->getMessage(), 0, $exception);
        }
    }
}
