<?php

namespace App\Repository;

use App\Entity\StockReservation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<StockReservation> */
class StockReservationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StockReservation::class);
    }

    /** Quantity held by active reservations of the product in the warehouse, optionally not counting one order's. */
    public function reservedQuantity(int $productId, int $warehouseId, ?int $exceptOrderId = null): int
    {
        $query = $this->createQueryBuilder('reservation')
            ->select('COALESCE(SUM(reservation.quantity), 0)')
            ->andWhere('IDENTITY(reservation.product) = :product')
            ->andWhere('IDENTITY(reservation.warehouse) = :warehouse')
            ->andWhere('reservation.status = :active')
            ->setParameter('product', $productId)
            ->setParameter('warehouse', $warehouseId)
            ->setParameter('active', 'active');
        if ($exceptOrderId !== null) {
            $query->andWhere('IDENTITY(reservation.order) <> :order')->setParameter('order', $exceptOrderId);
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    /** @return list<StockReservation> active reservations made before $before for open orders that are still unpaid */
    public function findUnpaidHeldBefore(\DateTimeImmutable $before): array
    {
        return $this->createQueryBuilder('reservation')
            ->join('reservation.order', 'online')
            ->andWhere('reservation.status = :active')
            ->andWhere('reservation.createdAt < :before')
            ->andWhere('online.status = :open')
            ->andWhere('online.paymentStatus = :pending')
            ->setParameter('active', 'active')
            ->setParameter('before', $before)
            ->setParameter('open', 'open')
            ->setParameter('pending', 'pending')
            ->orderBy('reservation.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
