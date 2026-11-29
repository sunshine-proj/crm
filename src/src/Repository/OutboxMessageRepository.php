<?php

namespace App\Repository;

use App\Entity\OutboxMessage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OutboxMessage> */
class OutboxMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OutboxMessage::class);
    }

    /** @return list<OutboxMessage> messages due for delivery, oldest first */
    public function findDue(\DateTimeImmutable $now, int $limit): array
    {
        return $this->createQueryBuilder('message')
            ->andWhere('message.status IN (:open)')
            ->andWhere('message.nextAttemptAt <= :now')
            ->setParameter('open', ['pending', 'failed'])
            ->setParameter('now', $now)
            ->orderBy('message.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
