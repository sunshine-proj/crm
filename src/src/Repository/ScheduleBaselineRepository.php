<?php

namespace App\Repository;

use App\Entity\ScheduleBaseline;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ScheduleBaseline> */
class ScheduleBaselineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, ScheduleBaseline::class); }
}
