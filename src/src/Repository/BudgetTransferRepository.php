<?php

namespace App\Repository;

use App\Entity\BudgetTransfer;
use App\Entity\CostCode;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BudgetTransfer> */
class BudgetTransferRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, BudgetTransfer::class); }

    /** @return list<BudgetTransfer> newest first */
    public function findForProject(Project $project, ?string $status = null): array
    {
        $criteria = ['project' => $project];
        if ($status !== null) {
            $criteria['status'] = $status;
        }

        return $this->findBy($criteria, ['id' => 'DESC']);
    }

    public function countUsing(CostCode $costCode): int
    {
        return $this->count(['fromCostCode' => $costCode]) + $this->count(['toCostCode' => $costCode]);
    }
}
