<?php

namespace App\Repository;

use App\Entity\Supplier;
use App\Entity\SubcontractorDocument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<SubcontractorDocument> */
class SubcontractorDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry) { parent::__construct($registry, SubcontractorDocument::class); }

    /** @return list<SubcontractorDocument> newest validity first */
    public function findForSupplier(Supplier $supplier): array
    {
        return $this->findBy(['supplier' => $supplier], ['validUntil' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * @return array<string, SubcontractorDocument> per kind, the accepted document valid longest; without one, the
     *                                              newest waiting for review or rejected
     */
    public function latestByKind(Supplier $supplier): array
    {
        $latest = [];
        foreach ($this->findForSupplier($supplier) as $document) {
            $current = $latest[$document->getKind()] ?? null;
            if ($current === null || ($current->getReviewStatus() !== 'accepted' && $document->getReviewStatus() === 'accepted')) {
                $latest[$document->getKind()] = $document;
            }
        }

        return $latest;
    }
}
