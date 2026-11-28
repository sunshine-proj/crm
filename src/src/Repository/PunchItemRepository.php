<?php

namespace App\Repository;

use App\Entity\PunchItem;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PunchItem> */
class PunchItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, PunchItem::class); }

    /** @return list<PunchItem> */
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

    /** @return array<string, int> number of items per status */
    public function countByStatus(Project $project): array
    {
        $counts = array_fill_keys(PunchItem::STATUSES, 0);
        foreach ($this->createQueryBuilder('item')->select('item.status AS status', 'COUNT(item.id) AS items')
            ->andWhere('item.project = :project')->setParameter('project', $project)
            ->groupBy('item.status')->getQuery()->getArrayResult() as $row) {
            $counts[$row['status']] = (int) $row['items'];
        }

        return $counts;
    }
}
