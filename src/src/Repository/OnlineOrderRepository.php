<?php

namespace App\Repository;

use App\Entity\OnlineOrder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OnlineOrder> */
class OnlineOrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OnlineOrder::class);
    }

    public function countAwaitingPayment(): int
    {
        return $this->count(['status' => 'open', 'paymentStatus' => 'pending']);
    }

    /** Open, paid orders whose sales order still has something to ship. */
    public function countToShip(): int
    {
        return (int) $this->createQueryBuilder('o')->select('COUNT(o.id)')->join('o.salesOrder', 'so')
            ->andWhere('o.status = :open')->andWhere('o.paymentStatus = :paid')->andWhere('so.status IN (:unshipped)')
            ->setParameter('open', 'open')->setParameter('paid', 'paid')->setParameter('unshipped', ['open', 'partially_shipped'])
            ->getQuery()->getSingleScalarResult();
    }
}
