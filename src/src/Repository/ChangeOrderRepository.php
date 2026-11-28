<?php

namespace App\Repository;

use App\Entity\ChangeOrder;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ChangeOrder> */
class ChangeOrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, ChangeOrder::class); }

    /** @return list<ChangeOrder> */
    public function findForProject(Project $project, ?string $status = null): array
    {
        $criteria = ['project' => $project];
        if ($status !== null) {
            $criteria['status'] = $status;
        }

        return $this->findBy($criteria, ['number' => 'ASC']);
    }

    public function nextNumber(Project $project): int
    {
        return 1 + (int) $this->createQueryBuilder('changeOrder')->select('MAX(changeOrder.number)')
            ->andWhere('changeOrder.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }
}
