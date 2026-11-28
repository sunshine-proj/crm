<?php

namespace App\Repository;

use App\Entity\Rfi;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Rfi> */
class RfiRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, Rfi::class); }

    /** @return list<Rfi> */
    public function findForProject(Project $project, ?string $status = null): array
    {
        $criteria = ['project' => $project];
        if ($status !== null) {
            $criteria['status'] = $status;
        }

        return $this->findBy($criteria, ['number' => 'DESC']);
    }

    public function nextNumber(Project $project): int
    {
        return 1 + (int) $this->createQueryBuilder('item')->select('MAX(item.number)')
            ->andWhere('item.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }

    /** @return list<Rfi> open RFIs of every project, for reminders */
    public function findOpen(): array
    {
        return $this->findBy(['status' => 'open'], ['dueDate' => 'ASC']);
    }
}
