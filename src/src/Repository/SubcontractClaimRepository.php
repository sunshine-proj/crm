<?php

namespace App\Repository;

use App\Entity\SubcontractClaim;
use App\Entity\Project;
use App\Entity\SubcontractAgreement;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SubcontractClaim> */
class SubcontractClaimRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, SubcontractClaim::class); }

    /** @return list<SubcontractClaim> */
    public function findForAgreement(SubcontractAgreement $agreement): array
    {
        return $this->findBy(['agreement' => $agreement], ['number' => 'ASC']);
    }

    public function nextNumber(SubcontractAgreement $agreement): int
    {
        return 1 + (int) $this->createQueryBuilder('claim')->select('MAX(claim.number)')
            ->andWhere('claim.agreement = :agreement')->setParameter('agreement', $agreement)
            ->getQuery()->getSingleScalarResult();
    }

    public function latestApproved(SubcontractAgreement $agreement): ?SubcontractClaim
    {
        return $this->findOneBy(['agreement' => $agreement, 'status' => 'approved'], ['number' => 'DESC']);
    }

    public function findOpen(SubcontractAgreement $agreement): ?SubcontractClaim
    {
        return $this->findOneBy(['agreement' => $agreement, 'status' => ['submitted', 'verified']]);
    }

    /**
     * Approved cumulative amount per agreement of the project (approved amounts only grow, so the maximum is the latest).
     *
     * @return array<int, int> agreement id => approved to date in minor units
     */
    public function approvedToDateByAgreement(Project $project): array
    {
        $rows = $this->createQueryBuilder('claim')
            ->select('IDENTITY(claim.agreement) AS agreement_id', 'MAX(claim.approvedMinor) AS approved')
            ->innerJoin('claim.agreement', 'agreement')
            ->andWhere('agreement.project = :project')->setParameter('project', $project)
            ->andWhere('claim.status = :approved')->setParameter('approved', 'approved')
            ->groupBy('claim.agreement')
            ->getQuery()->getArrayResult();
        $approved = [];
        foreach ($rows as $row) {
            $approved[(int) $row['agreement_id']] = (int) $row['approved'];
        }

        return $approved;
    }

    /** @return list<SubcontractClaim> approved claims with an amount payable that have no vendor bill yet, oldest first */
    public function awaitingPayable(): array
    {
        return $this->createQueryBuilder('claim')
            ->innerJoin('claim.agreement', 'agreement')->addSelect('agreement')
            ->innerJoin('agreement.supplier', 'supplier')->addSelect('supplier')
            ->andWhere('claim.status = :approved')->setParameter('approved', 'approved')
            ->andWhere('claim.payableBill IS NULL')
            ->andWhere('claim.netPayableMinor > 0')
            ->orderBy('claim.decidedAt', 'ASC')
            ->getQuery()->getResult();
    }

    /** @return list<SubcontractClaim> submitted claims of the given projects (all projects when null), oldest first */
    public function awaitingVerification(?array $projectIds): array
    {
        $builder = $this->createQueryBuilder('claim')
            ->innerJoin('claim.agreement', 'agreement')->addSelect('agreement')
            ->innerJoin('agreement.supplier', 'supplier')->addSelect('supplier')
            ->andWhere('claim.status = :submitted')->setParameter('submitted', 'submitted')
            ->orderBy('claim.createdAt', 'ASC');
        if ($projectIds !== null) {
            if ($projectIds === []) {
                return [];
            }
            $builder->andWhere('IDENTITY(agreement.project) IN (:projects)')->setParameter('projects', $projectIds);
        }

        return $builder->getQuery()->getResult();
    }
}
