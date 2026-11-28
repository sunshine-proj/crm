<?php

namespace App\Repository;

use App\Entity\SafetyRecord;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SafetyRecord> */
class SafetyRecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, SafetyRecord::class); }

    public function nextNumber(\App\Entity\Project $project): int
    {
        return 1 + (int) $this->createQueryBuilder('row')->select('COUNT(row.id)')
            ->andWhere('row.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }
}
