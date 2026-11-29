<?php

namespace App\Repository;

use App\Entity\FulfilmentPartner;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FulfilmentPartner> */
class FulfilmentPartnerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FulfilmentPartner::class);
    }
}
