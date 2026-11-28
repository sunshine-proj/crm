<?php

namespace App\Service\Construction;

use App\Entity\SubcontractAgreement;
use App\Entity\SubcontractorDocument;
use App\Entity\Supplier;
use App\Entity\User;
use App\Repository\SubcontractorDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Whether a subcontractor's compliance documents cover what a subcontract requires on a given day. A claim on a
 * non-compliant subcontract can be approved or billed only with an administrator's recorded override.
 */
final class SubcontractCompliance
{
    public function __construct(
        private readonly SubcontractorDocumentRepository $documents,
        private readonly ContractService $contracts,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $input kind, reference, valid_until */
    public function record(Supplier $supplier, array $input, User $actor): SubcontractorDocument
    {
        $validUntil = $this->contracts->date($input['valid_until'] ?? null, 'Valid until');
        $document = ConstructionRefused::guard(static fn (): SubcontractorDocument => new SubcontractorDocument($supplier, (string) ($input['kind'] ?? ''), (string) ($input['reference'] ?? ''), $validUntil, $actor));
        $this->entityManager->persist($document);
        $this->entityManager->flush();

        return $document;
    }

    /**
     * @return list<array{kind: string, document: SubcontractorDocument|null, valid: bool}> one row per required kind
     */
    public function status(SubcontractAgreement $agreement, \DateTimeImmutable $day): array
    {
        $latest = $this->documents->latestByKind($agreement->getSupplier());

        return array_map(static fn (string $kind): array => [
            'kind' => $kind,
            'document' => $latest[$kind] ?? null,
            'valid' => isset($latest[$kind]) && $latest[$kind]->isValidOn($day),
        ], $agreement->getRequiredDocuments());
    }

    /** @return list<string> required kinds that are missing or expired on the day */
    public function gaps(SubcontractAgreement $agreement, \DateTimeImmutable $day): array
    {
        return array_values(array_map(static fn (array $row): string => $row['kind'], array_filter($this->status($agreement, $day), static fn (array $row): bool => !$row['valid'])));
    }
}
