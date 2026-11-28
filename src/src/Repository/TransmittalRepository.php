<?php

namespace App\Repository;

use App\Entity\Transmittal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Transmittal> */
class TransmittalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, Transmittal::class); }

    public function nextNumber(\App\Entity\Project $project): int
    {
        return 1 + (int) $this->createQueryBuilder('row')->select('MAX(row.number)')
            ->andWhere('row.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }
}
