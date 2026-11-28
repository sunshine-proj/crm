<?php

namespace App\Repository;

use App\Entity\AuthorityApproval;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AuthorityApproval> */
class AuthorityApprovalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, AuthorityApproval::class); }
}
