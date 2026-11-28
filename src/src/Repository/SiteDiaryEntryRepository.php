<?php

namespace App\Repository;

use App\Entity\SiteDiaryEntry;
use App\Entity\Project;
use Doctrine\DBAL\Types\Types;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SiteDiaryEntry> */
class SiteDiaryEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, SiteDiaryEntry::class); }

    /** @return list<SiteDiaryEntry> newest first */
    public function findForProject(Project $project, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to, int $limit = 366): array
    {
        $builder = $this->createQueryBuilder('entry')
            ->andWhere('entry.project = :project')->setParameter('project', $project)
            ->orderBy('entry.entryDate', 'DESC')->setMaxResults($limit);
        if ($from !== null) {
            $builder->andWhere('entry.entryDate >= :from')->setParameter('from', $from, Types::DATE_IMMUTABLE);
        }
        if ($to !== null) {
            $builder->andWhere('entry.entryDate <= :to')->setParameter('to', $to, Types::DATE_IMMUTABLE);
        }

        return $builder->getQuery()->getResult();
    }
}
