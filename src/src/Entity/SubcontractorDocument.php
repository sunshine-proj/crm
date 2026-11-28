<?php

namespace App\Entity;

use App\Repository\SubcontractorDocumentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A compliance document of a subcontractor (insurance, licence, safety certificate, tax clearance) with the date it
 * is valid until. Append-only: a renewal is a new record. Subcontracts name the kinds they require; claims cannot be
 * approved or billed while one of them is missing or expired, unless an administrator records an override.
 */
#[ORM\Entity(repositoryClass: SubcontractorDocumentRepository::class)]
#[ORM\Table(name: 'subcontractor_document')]
#[ORM\Index(columns: ['supplier_id', 'kind'], name: 'idx_subcontractor_document_kind')]
class SubcontractorDocument
{
    public const KINDS = ['insurance', 'licence', 'safety_certificate', 'tax_clearance'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Supplier $supplier;

    #[ORM\Column(length: 24)]
    private string $kind;

    #[ORM\Column(length: 120)]
    private string $reference;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $validUntil;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    /** accepted counts towards compliance; a document with a file waits in pending_review for a second person. */
    #[ORM\Column(length: 16, options: ['default' => 'accepted'])]
    private string $reviewStatus = 'accepted';

    #[ORM\Column(length: 48, nullable: true)]
    private ?string $storedName = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fileName = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $mimeType = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $sha256 = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $reviewedBy = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $reviewNote = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Supplier $supplier, string $kind, string $reference, \DateTimeImmutable $validUntil, User $recordedBy)
    {
        $reference = trim($reference);
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Document kind must be one of '.implode(', ', self::KINDS).'.');
        }
        if ($reference === '' || mb_strlen($reference) > 120) {
            throw new \InvalidArgumentException('Give the document reference (policy or certificate number, up to 120 characters).');
        }
        $this->supplier = $supplier;
        $this->kind = $kind;
        $this->reference = $reference;
        $this->validUntil = $validUntil;
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getSupplier(): Supplier { return $this->supplier; }
    public function getKind(): string { return $this->kind; }
    public function getReference(): string { return $this->reference; }
    public function getValidUntil(): \DateTimeImmutable { return $this->validUntil; }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isValidOn(\DateTimeImmutable $day): bool { return $this->reviewStatus === 'accepted' && $this->validUntil >= $day->setTime(0, 0); }
    public function getReviewStatus(): string { return $this->reviewStatus; }
    public function getStoredName(): ?string { return $this->storedName; }
    public function getFileName(): ?string { return $this->fileName; }
    public function getMimeType(): ?string { return $this->mimeType; }
    public function getSha256(): ?string { return $this->sha256; }
    public function getReviewedBy(): ?User { return $this->reviewedBy; }
    public function getReviewNote(): ?string { return $this->reviewNote; }

    /** Attaching the certificate itself sends the document to review; until a second person accepts it, it does not count. */
    public function attachFile(StoredFile $file): static
    {
        if ($this->storedName !== null) {
            throw new \DomainException('The document already has its file; record a renewal as a new document.');
        }
        $this->storedName = $file->storedName;
        $this->fileName = $file->originalName;
        $this->mimeType = $file->mimeType;
        $this->sha256 = $file->sha256;
        $this->reviewStatus = 'pending_review';

        return $this;
    }

    public function review(bool $accept, string $note, User $reviewer): static
    {
        if ($this->reviewStatus !== 'pending_review') {
            throw new \DomainException('Only a document waiting for review can be reviewed.');
        }
        if ($reviewer->getId() === $this->recordedBy->getId()) {
            throw new \DomainException('Someone other than the person who recorded it reviews the document.');
        }
        $note = trim($note);
        if (!$accept && $note === '') {
            throw new \InvalidArgumentException('Say why the document is rejected.');
        }
        $this->reviewStatus = $accept ? 'accepted' : 'rejected';
        $this->reviewedBy = $reviewer;
        $this->reviewNote = $note === '' ? null : mb_substr($note, 0, 500);

        return $this;
    }
}
