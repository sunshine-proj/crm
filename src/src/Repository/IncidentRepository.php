<?php

namespace App\Repository;

use App\Entity\Incident;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Incident> */
class IncidentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, Incident::class); }

    public function nextNumber(\App\Entity\Project $project): int
    {
        return 1 + (int) $this->createQueryBuilder('row')->select("MAX(row.number)")
            ->andWhere('row.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }
}
