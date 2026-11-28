<?php

namespace App\Repository;

use App\Entity\RetentionRelease;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RetentionRelease> */
class RetentionReleaseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, RetentionRelease::class); }

    /** @return list<RetentionRelease> */
    public function findForProject(Project $project): array
    {
        return $this->findBy(['project' => $project], ['id' => 'ASC']);
    }

    public function releasedMinor(Project $project): int
    {
        return (int) $this->createQueryBuilder('release')->select('COALESCE(SUM(release.amountMinor), 0)')
            ->andWhere('release.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }
}
