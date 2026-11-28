<?php

namespace App\Repository;

use App\Entity\SubcontractAgreement;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SubcontractAgreement> */
class SubcontractAgreementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, SubcontractAgreement::class); }

    /** @return list<SubcontractAgreement> */
    public function findForProject(Project $project): array
    {
        return $this->createQueryBuilder('agreement')
            ->innerJoin('agreement.supplier', 'supplier')->addSelect('supplier')
            ->innerJoin('agreement.costCode', 'costCode')->addSelect('costCode')
            ->andWhere('agreement.project = :project')->setParameter('project', $project)
            ->orderBy('agreement.number', 'ASC')
            ->getQuery()->getResult();
    }

    public function nextNumber(Project $project): int
    {
        return 1 + (int) $this->createQueryBuilder('agreement')->select('MAX(agreement.number)')
            ->andWhere('agreement.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }
}
