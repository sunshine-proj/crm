<?php

namespace App\Repository;

use App\Entity\Customer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Customer> */
class CustomerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Customer::class);
    }

    /** @return list<Customer> customers whose name or email contains $text, erased ones left out */
    public function search(string $text, int $limit = 100): array
    {
        $query = $this->createQueryBuilder('customer')->andWhere('customer.erasedAt IS NULL')->orderBy('customer.name', 'ASC')->addOrderBy('customer.id', 'ASC')->setMaxResults($limit);
        $text = mb_strtolower(trim($text));
        if ($text !== '') {
            $query->andWhere('LOWER(customer.name) LIKE :text OR customer.email LIKE :text')->setParameter('text', '%'.addcslashes($text, '%_\\').'%');
        }

        return $query->getQuery()->getResult();
    }
}
