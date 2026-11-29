<?php

namespace App\Repository;

use App\Entity\BusinessProfile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<BusinessProfile> */
class BusinessProfileRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BusinessProfile::class);
    }

    /** @return array<string, BusinessProfile> stored rows by profile key */
    public function byKey(): array
    {
        $rows = [];
        foreach ($this->findAll() as $profile) {
            $rows[$profile->getKey()] = $profile;
        }

        return $rows;
    }
}
