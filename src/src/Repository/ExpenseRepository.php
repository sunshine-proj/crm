<?php

namespace App\Repository;

use App\Entity\Expense;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Expense> */
class ExpenseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, Expense::class); }

    /** @return list<Expense> */
    public function findFiltered(?int $projectId = null, ?string $status = null): array
    {
        $query = $this->createQueryBuilder('expense')
            ->leftJoin('expense.project', 'project')->addSelect('project')
            ->leftJoin('expense.submitter', 'submitter')->addSelect('submitter')
            ->orderBy('expense.expenseDate', 'DESC')->addOrderBy('expense.id', 'DESC');
        if ($projectId !== null) $query->andWhere('IDENTITY(expense.project) = :projectId')->setParameter('projectId', $projectId);
        if ($status !== null) $query->andWhere('expense.status = :status')->setParameter('status', $status);
        return $query->getQuery()->getResult();
    }

    /**
     * Approved expenses of a project per cost code (null: unallocated) and currency.
     *
     * @return list<array{cost_code_id: int|null, currency: string, cost: int, entries: int}>
     */
    public function approvedCostByCostCode(int $projectId): array
    {
        $rows = $this->createQueryBuilder('expense')
            ->select('IDENTITY(expense.costCode) AS cost_code_id', 'expense.currency AS currency', 'SUM(expense.amountMinor) AS cost', 'COUNT(expense.id) AS entries')
            ->andWhere('IDENTITY(expense.project) = :projectId')->setParameter('projectId', $projectId)
            ->andWhere('expense.status = :approved')->setParameter('approved', 'approved')
            ->groupBy('cost_code_id')->addGroupBy('expense.currency')
            ->getQuery()->getArrayResult();

        return array_map(static fn (array $row): array => [
            'cost_code_id' => $row['cost_code_id'] !== null ? (int) $row['cost_code_id'] : null,
            'currency' => (string) $row['currency'],
            'cost' => (int) $row['cost'],
            'entries' => (int) $row['entries'],
        ], $rows);
    }
}
