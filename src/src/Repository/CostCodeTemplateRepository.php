<?php

namespace App\Repository;

use App\Entity\CostCodeTemplate;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CostCodeTemplate> */
class CostCodeTemplateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, CostCodeTemplate::class); }
}
