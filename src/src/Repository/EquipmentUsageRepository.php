<?php

namespace App\Repository;

use App\Entity\EquipmentUsage;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<EquipmentUsage> */
class EquipmentUsageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, EquipmentUsage::class); }

    /**
     * Charges to a project per cost code (null: none or unknown) and currency.
     *
     * @return list<array{cost_code_id: int|null, currency: string, amount: int}>
     */
    public function chargesByCostCode(Project $project): array
    {
        $field = 'EquipmentUsage' === 'EquipmentUsage' ? 'row.chargeMinor' : 'row.amountMinor';
        $rows = $this->createQueryBuilder('row')
            ->select('IDENTITY(row.costCode) AS cost_code_id', 'row.currency AS currency', "SUM($field) AS amount")
            ->andWhere('row.project = :project')->setParameter('project', $project)
            ->groupBy('cost_code_id')->addGroupBy('row.currency')
            ->getQuery()->getArrayResult();

        return array_map(static fn (array $row): array => ['cost_code_id' => $row['cost_code_id'] !== null ? (int) $row['cost_code_id'] : null, 'currency' => (string) $row['currency'], 'amount' => (int) $row['amount']], $rows);
    }
}
