<?php

namespace App\Repository;

use App\Entity\CostCode;
use App\Entity\CostForecastEntry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CostForecastEntry> */
class CostForecastEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, CostForecastEntry::class); }

    /** @return list<CostForecastEntry> newest first */
    public function findForCostCode(CostCode $costCode): array
    {
        return $this->findBy(['costCode' => $costCode], ['recordedAt' => 'DESC', 'id' => 'DESC']);
    }
}
