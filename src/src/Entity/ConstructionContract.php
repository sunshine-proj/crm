<?php

namespace App\Entity;

use App\Repository\ConstructionContractRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The main contract of a construction project with its client: currency, retention and certificate tax code. The
 * contract value is the sum of its items (original bill items plus approved change orders). Original items and
 * cost-code budgets are locked once the first payment application has been submitted; later changes go through
 * change orders.
 */
#[ORM\Entity(repositoryClass: ConstructionContractRepository::class)]
#[ORM\Table(name: 'construction_contract')]
#[ORM\UniqueConstraint(name: 'uniq_construction_contract_project', columns: ['project_id'])]
class ConstructionContract
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 3)]
    private string $currency;

    /** Retention withheld from each certificate, in basis points of the cumulative certified value. */
    #[ORM\Column]
    private int $retentionBp;

    /** Tax code put on certificate and retention invoices (for example a reverse-charge code); null uses the default. */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $taxCode = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $clientReference = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $practicalCompletionDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $defectsLiabilityEndDate = null;

    /** Advance payment to the contractor, invoiced once and recovered from certificates. */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $advanceMinor = 0;

    /** Share of the cumulative certified value recovered against the advance, in basis points. */
    #[ORM\Column(options: ['default' => 0])]
    private int $advanceRecoveryBp = 0;

    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Invoice $advanceInvoice = null;

    /** Set when the first payment application is submitted. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $billingStartedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Project $project, string $currency, int $retentionBp)
    {
        $this->project = $project;
        $this->currency = $currency;
        $this->setRetentionBp($retentionBp);
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getCurrency(): string { return $this->currency; }
    public function getRetentionBp(): int { return $this->retentionBp; }
    public function getTaxCode(): ?string { return $this->taxCode; }
    public function getClientReference(): ?string { return $this->clientReference; }
    public function getPracticalCompletionDate(): ?\DateTimeImmutable { return $this->practicalCompletionDate; }
    public function getDefectsLiabilityEndDate(): ?\DateTimeImmutable { return $this->defectsLiabilityEndDate; }
    public function getBillingStartedAt(): ?\DateTimeImmutable { return $this->billingStartedAt; }
    public function isBillingStarted(): bool { return $this->billingStartedAt !== null; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getAdvanceMinor(): int { return $this->advanceMinor; }
    public function getAdvanceRecoveryBp(): int { return $this->advanceRecoveryBp; }
    public function getAdvanceInvoice(): ?Invoice { return $this->advanceInvoice; }

    /** Recovery against certificates starts once the advance has been invoiced. */
    public function isAdvanceInvoiced(): bool { return $this->advanceInvoice !== null; }

    public function setAdvance(int $advanceMinor, int $recoveryBp): static
    {
        if ($advanceMinor === $this->advanceMinor && $recoveryBp === $this->advanceRecoveryBp) {
            return $this;
        }
        if ($this->advanceInvoice !== null) {
            throw new \DomainException('The advance cannot change after it has been invoiced.');
        }
        if ($advanceMinor < 0 || $recoveryBp < 0 || $recoveryBp > 10_000 || ($advanceMinor > 0 && $recoveryBp === 0)) {
            throw new \InvalidArgumentException('An advance needs a recovery percentage between 0.01% and 100%.');
        }
        $this->advanceMinor = $advanceMinor;
        $this->advanceRecoveryBp = $advanceMinor === 0 ? 0 : $recoveryBp;
        $this->touch();

        return $this;
    }

    public function markAdvanceInvoiced(Invoice $invoice): static
    {
        if ($this->advanceMinor < 1 || $this->advanceInvoice !== null) {
            throw new \DomainException($this->advanceMinor < 1 ? 'The contract has no advance payment.' : 'The advance has already been invoiced.');
        }
        $this->advanceInvoice = $invoice;
        $this->touch();

        return $this;
    }

    public function releaseAdvanceInvoice(): static
    {
        $this->advanceInvoice = null;
        $this->touch();

        return $this;
    }

    public function changeCurrency(string $currency): static
    {
        $this->currency = $currency;
        $this->touch();

        return $this;
    }

    public function setRetentionBp(int $retentionBp): static
    {
        if ($retentionBp < 0 || $retentionBp > 2_000) {
            throw new \InvalidArgumentException('Retention must be between 0% and 20%.');
        }
        if ($this->billingStartedAt !== null && $retentionBp !== $this->retentionBp) {
            throw new \DomainException('Retention cannot change after billing has started.');
        }
        $this->retentionBp = $retentionBp;
        $this->touch();

        return $this;
    }

    public function describe(?string $taxCode, ?string $clientReference, ?\DateTimeImmutable $practicalCompletion, ?\DateTimeImmutable $defectsEnd): static
    {
        if ($practicalCompletion === null && $defectsEnd !== null) {
            throw new \InvalidArgumentException('The defects liability period ends after practical completion; set that date first.');
        }
        if ($practicalCompletion !== null && $defectsEnd !== null && $defectsEnd < $practicalCompletion) {
            throw new \InvalidArgumentException('The defects liability period cannot end before practical completion.');
        }
        $this->taxCode = $taxCode;
        $this->clientReference = $clientReference;
        $this->practicalCompletionDate = $practicalCompletion;
        $this->defectsLiabilityEndDate = $defectsEnd;
        $this->touch();

        return $this;
    }

    public function markBillingStarted(): static
    {
        $this->billingStartedAt ??= new \DateTimeImmutable();

        return $this;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
