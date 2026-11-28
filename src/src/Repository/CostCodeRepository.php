<?php

namespace App\Repository;

use App\Entity\CostCode;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CostCode> */
class CostCodeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, CostCode::class); }

    /** @return list<CostCode> */
    public function findForProject(Project $project): array
    {
        return $this->findBy(['project' => $project], ['code' => 'ASC']);
    }
}
