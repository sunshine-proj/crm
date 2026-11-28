<?php

namespace App\Repository;

use App\Entity\Project;
use App\Entity\RevenueRecognitionEntry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RevenueRecognitionEntry> */
class RevenueRecognitionEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, RevenueRecognitionEntry::class); }

    public function latest(Project $project): ?RevenueRecognitionEntry
    {
        return $this->findOneBy(['project' => $project], ['asOf' => 'DESC', 'id' => 'DESC']);
    }
}
