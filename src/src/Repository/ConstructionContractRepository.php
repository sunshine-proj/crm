<?php

namespace App\Repository;

use App\Entity\ConstructionContract;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ConstructionContract> */
class ConstructionContractRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, ConstructionContract::class); }

    public function findForProject(Project $project): ?ConstructionContract
    {
        return $this->findOneBy(['project' => $project]);
    }
}
