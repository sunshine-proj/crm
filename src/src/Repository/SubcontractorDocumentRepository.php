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

    /** @return array<string, SubcontractorDocument> the document of each kind that is valid longest */
    public function latestByKind(Supplier $supplier): array
    {
        $latest = [];
        foreach ($this->findForSupplier($supplier) as $document) {
            $latest[$document->getKind()] ??= $document;
        }

        return $latest;
    }
}
