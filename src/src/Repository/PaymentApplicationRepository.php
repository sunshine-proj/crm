<?php

namespace App\Repository;

use App\Entity\PaymentApplication;
use App\Entity\Project;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PaymentApplication> */
class PaymentApplicationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, PaymentApplication::class); }

    /** @return list<PaymentApplication> */
    public function findForProject(Project $project): array
    {
        return $this->findBy(['project' => $project], ['number' => 'ASC']);
    }

    public function nextNumber(Project $project): int
    {
        return 1 + (int) $this->createQueryBuilder('application')->select('MAX(application.number)')
            ->andWhere('application.project = :project')->setParameter('project', $project)
            ->getQuery()->getSingleScalarResult();
    }

    /** The most recent certified (or invoiced) application, which carries the cumulative position to date. */
    public function latestCertified(Project $project): ?PaymentApplication
    {
        return $this->createQueryBuilder('application')
            ->andWhere('application.project = :project')->setParameter('project', $project)
            ->andWhere('application.status IN (:statuses)')->setParameter('statuses', ['certified', 'invoiced'])
            ->orderBy('application.number', 'DESC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /** An application still in progress: draft, submitted, or certified with an amount not yet invoiced. */
    public function findUnfinished(Project $project): ?PaymentApplication
    {
        foreach ($this->findBy(['project' => $project, 'status' => ['draft', 'submitted', 'certified']], ['number' => 'ASC']) as $application) {
            if ($application->getStatus() !== 'certified' || $application->awaitsInvoice()) {
                return $application;
            }
        }

        return null;
    }
}
