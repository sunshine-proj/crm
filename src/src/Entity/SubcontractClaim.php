<?php

namespace App\Entity;

use App\Repository\SubcontractClaimRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A subcontractor's cumulative payment claim for a period. The site checks the work (verified ≤ claimed), then a
 * quantity surveyor other than the verifier approves (approved ≤ verified). Lifecycle submitted → verified → approved,
 * or rejected at either step. `net_payable` is what this claim adds after retention:
 * (approved − retention) − (previously approved − previous retention).
 */
#[ORM\Entity(repositoryClass: SubcontractClaimRepository::class)]
#[ORM\Table(name: 'subcontract_claim')]
#[ORM\UniqueConstraint(name: 'uniq_subcontract_claim_number', columns: ['agreement_id', 'number'])]
#[ORM\Index(columns: ['agreement_id', 'status'], name: 'idx_subcontract_claim_status')]
class SubcontractClaim
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SubcontractAgreement::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private SubcontractAgreement $agreement;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $periodEnd;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $supplierReference;

    #[ORM\Column(length: 16)]
    private string $status = 'submitted';

    #[ORM\Column(type: Types::BIGINT)]
    private int $claimedMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $previousApprovedMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $previousRetentionMinor;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $verifiedMinor = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $approvedMinor = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $retentionMinor = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $netPayableMinor = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $verifiedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $comment = null;

    /** Why an administrator let the claim through with missing or expired compliance documents. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $complianceOverride = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $complianceOverrideBy = null;

    #[ORM\OneToOne(targetEntity: PayableBill::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?PayableBill $payableBill = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(SubcontractAgreement $agreement, int $number, \DateTimeImmutable $periodEnd, int $claimedMinor, int $previousApprovedMinor, int $previousRetentionMinor, ?string $supplierReference, User $recordedBy)
    {
        if (!$agreement->isActive()) {
            throw new \DomainException('Claims can only be recorded on an active subcontract.');
        }
        if ($claimedMinor < $previousApprovedMinor || $claimedMinor > $agreement->getValueMinor()) {
            throw new \InvalidArgumentException('The cumulative claim must be at least what was approved before and at most the subcontract value.');
        }
        $this->agreement = $agreement;
        $this->number = $number;
        $this->periodEnd = $periodEnd;
        $this->claimedMinor = $claimedMinor;
        $this->previousApprovedMinor = $previousApprovedMinor;
        $this->previousRetentionMinor = $previousRetentionMinor;
        $this->supplierReference = $supplierReference;
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAgreement(): SubcontractAgreement { return $this->agreement; }
    public function getNumber(): int { return $this->number; }
    public function getPeriodEnd(): \DateTimeImmutable { return $this->periodEnd; }
    public function getSupplierReference(): ?string { return $this->supplierReference; }
    public function getStatus(): string { return $this->status; }
    public function isOpen(): bool { return in_array($this->status, ['submitted', 'verified'], true); }
    public function getClaimedMinor(): int { return $this->claimedMinor; }
    public function getPreviousApprovedMinor(): int { return $this->previousApprovedMinor; }
    public function getPreviousRetentionMinor(): int { return $this->previousRetentionMinor; }
    public function getVerifiedMinor(): ?int { return $this->verifiedMinor; }
    public function getApprovedMinor(): ?int { return $this->approvedMinor; }
    public function getRetentionMinor(): ?int { return $this->retentionMinor; }
    public function getNetPayableMinor(): ?int { return $this->netPayableMinor; }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function getVerifiedBy(): ?User { return $this->verifiedBy; }
    public function getVerifiedAt(): ?\DateTimeImmutable { return $this->verifiedAt; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
    public function getComment(): ?string { return $this->comment; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getComplianceOverride(): ?string { return $this->complianceOverride; }
    public function getComplianceOverrideBy(): ?User { return $this->complianceOverrideBy; }
    public function getPayableBill(): ?PayableBill { return $this->payableBill; }
    public function awaitsPayable(): bool { return $this->status === 'approved' && $this->payableBill === null && ($this->netPayableMinor ?? 0) > 0; }

    public function overrideCompliance(string $reason, User $administrator): static
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new \InvalidArgumentException('Give the reason for the compliance override (up to 500 characters).');
        }
        $this->complianceOverride = $reason;
        $this->complianceOverrideBy = $administrator;

        return $this;
    }

    public function billAs(PayableBill $bill): static
    {
        if (!$this->awaitsPayable()) {
            throw new \DomainException('Only an approved claim with an amount payable and no bill yet can be billed.');
        }
        $this->payableBill = $bill;

        return $this;
    }

    public function verify(int $verifiedMinor, User $verifier, ?string $comment): static
    {
        if ($this->status !== 'submitted') {
            throw new \DomainException('Only a submitted claim can be verified.');
        }
        if ($verifiedMinor < $this->previousApprovedMinor || $verifiedMinor > $this->claimedMinor) {
            throw new \InvalidArgumentException('The verified amount must lie between what was approved before and what is claimed.');
        }
        $this->verifiedMinor = $verifiedMinor;
        $this->verifiedBy = $verifier;
        $this->verifiedAt = new \DateTimeImmutable();
        $this->comment = $this->cleanComment($comment);
        $this->status = 'verified';

        return $this;
    }

    public function approve(int $approvedMinor, int $retentionMinor, User $approver, ?string $comment): static
    {
        if ($this->status !== 'verified' || $this->verifiedMinor === null) {
            throw new \DomainException('Only a verified claim can be approved.');
        }
        if ($this->verifiedBy?->getId() === $approver->getId()) {
            throw new \DomainException('The person who verified the claim cannot also approve it.');
        }
        if ($approvedMinor < $this->previousApprovedMinor || $approvedMinor > $this->verifiedMinor) {
            throw new \InvalidArgumentException('The approved amount must lie between what was approved before and what was verified.');
        }
        if ($retentionMinor < 0 || $retentionMinor > $approvedMinor) {
            throw new \InvalidArgumentException('Retention cannot exceed the approved amount.');
        }
        $this->approvedMinor = $approvedMinor;
        $this->retentionMinor = $retentionMinor;
        $this->netPayableMinor = ($approvedMinor - $retentionMinor) - ($this->previousApprovedMinor - $this->previousRetentionMinor);
        $this->decidedBy = $approver;
        $this->decidedAt = new \DateTimeImmutable();
        $this->comment = $this->cleanComment($comment) ?? $this->comment;
        $this->status = 'approved';

        return $this;
    }

    public function reject(User $actor, string $reason): static
    {
        if (!$this->isOpen()) {
            throw new \DomainException('Only an open claim can be rejected.');
        }
        $reason = $this->cleanComment($reason);
        if ($reason === null) {
            throw new \InvalidArgumentException('Give a reason for the rejection.');
        }
        $this->decidedBy = $actor;
        $this->decidedAt = new \DateTimeImmutable();
        $this->comment = $reason;
        $this->status = 'rejected';

        return $this;
    }

    private function cleanComment(?string $comment): ?string
    {
        return $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 500) : null;
    }
}
