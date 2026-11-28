<?php

namespace App\Repository;

use App\Entity\ContractItem;
use App\Entity\ConstructionContract;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ContractItem> */
class ContractItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, ContractItem::class); }

    /** @return list<ContractItem> original items first, then variations, each in code order */
    public function findForContract(ConstructionContract $contract): array
    {
        return $this->createQueryBuilder('item')
            ->leftJoin('item.costCode', 'costCode')->addSelect('costCode')
            ->andWhere('item.contract = :contract')->setParameter('contract', $contract)
            ->addSelect('CASE WHEN item.changeOrder IS NULL THEN 0 ELSE 1 END AS HIDDEN variationOrder')
            ->orderBy('variationOrder', 'ASC')
            ->addOrderBy('item.code', 'ASC')
            ->getQuery()->getResult();
    }
}
