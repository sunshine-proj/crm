<?php

namespace App\Repository;

use App\Entity\CostResourcePrice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CostResourcePrice> */
class CostResourcePriceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, CostResourcePrice::class); }
}
