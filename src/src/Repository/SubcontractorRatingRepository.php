<?php

namespace App\Repository;

use App\Entity\SubcontractorRating;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SubcontractorRating> */
class SubcontractorRatingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, SubcontractorRating::class); }
}
