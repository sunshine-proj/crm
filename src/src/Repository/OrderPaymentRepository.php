<?php

namespace App\Repository;

use App\Entity\OrderPayment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OrderPayment> */
class OrderPaymentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrderPayment::class);
    }

    /** @return list<OrderPayment> online payments whose receipt settled the invoice */
    public function findSettling(\App\Entity\Invoice $invoice): array
    {
        return $this->createQueryBuilder('orderPayment')
            ->join('orderPayment.settledPayment', 'receipt')
            ->andWhere('receipt.invoice = :invoice')
            ->setParameter('invoice', $invoice)
            ->getQuery()
            ->getResult();
    }
}
