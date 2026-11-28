<?php

namespace App\Repository;

use App\Entity\CrewTimesheet;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<CrewTimesheet> */
class CrewTimesheetRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, CrewTimesheet::class); }

    /** @return list<CrewTimesheet> newest first */
    public function findForProject(Project $project, int $limit = 100): array
    {
        return $this->findBy(['project' => $project], ['workDate' => 'DESC', 'id' => 'DESC'], $limit);
    }
}
