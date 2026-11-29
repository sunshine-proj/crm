<?php

namespace App\Service\Inventory;

use App\Entity\Product;
use App\Entity\StockMovement;
use App\Entity\Warehouse;
use App\Service\Ecommerce\StockReservations;
use App\Service\InventoryValuationService;
use App\Service\StockLedger;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moves stock between two warehouses (for example from the yard to a construction site store) in one transaction:
 * an outbound and an inbound movement, and, when valuation is on, the stock's value at the source average cost.
 * Stock reserved for online orders at the source stays there.
 */
final class StockTransfer
{
    public function __construct(
        private readonly StockLedger $stock,
        private readonly InventoryValuationService $valuation,
        private readonly StockReservations $reservations,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return array{0: StockMovement, 1: StockMovement} */
    public function move(Product $product, Warehouse $from, Warehouse $to, int $quantity, \DateTimeImmutable $date, string $memo): array
    {
        if ($from->getId() === $to->getId()) {
            throw new \InvalidArgumentException('Choose two different warehouses.');
        }
        if ($quantity < 1 || $quantity > 1_000_000_000) {
            throw new \InvalidArgumentException('Transfer a positive whole quantity.');
        }
        if (!$from->isActive() || !$to->isActive()) {
            throw new \DomainException('Both warehouses must be active.');
        }
        $memo = mb_substr(trim($memo) === '' ? sprintf('Transfer %s to %s', $from->getCode(), $to->getCode()) : trim($memo), 0, 255);

        return $this->entityManager->wrapInTransaction(function () use ($product, $from, $to, $quantity, $date, $memo): array {
            $out = $this->stock->record($product, $from, 'transfer_out', -$quantity, 'transfer', null, $date, $memo);
            $this->reservations->assertCovered($product, $from, $quantity);
            $in = $this->stock->record($product, $to, 'transfer_in', $quantity, 'transfer', null, $date, $memo);
            $this->entityManager->flush();
            $this->valuation->recordTransfer((int) $out->getId(), (int) $in->getId(), $product, $from, $to, $quantity, $date);
            $this->entityManager->flush();

            return [$out, $in];
        });
    }
}
