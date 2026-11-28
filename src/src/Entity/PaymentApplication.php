<?php

namespace App\Entity;

use App\Repository\PaymentApplicationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A progress claim to the client for a period: cumulative progress per contract item, then the amounts the client's
 * certifier accepted. Lifecycle draft → submitted → certified → invoiced; a submitted claim can be returned to draft.
 * All amounts are cumulative to date except `net_due`, which is what this certificate adds:
 * (certified − retention − advance recovered) − (the same three amounts on the previous certificate).
 */
#[ORM\Entity(repositoryClass: PaymentApplicationRepository::class)]
#[ORM\Table(name: 'payment_application')]
#[ORM\UniqueConstraint(name: 'uniq_payment_application_number', columns: ['project_id', 'number'])]
#[ORM\Index(columns: ['invoice_id'], name: 'idx_payment_application_invoice')]
class PaymentApplication
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $periodEnd;

    #[ORM\Column(length: 16)]
    private string $status = 'draft';

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column]
    private int $retentionBp;

    /**
     * @var list<array{item_id: int, code: string, description: string, item_amount_minor: int, previous_certified_minor: int, claimed_cumulative_minor: int, certified_cumulative_minor: int|null}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $lines = [];

    #[ORM\Column(type: Types::BIGINT)]
    private int $previousCertifiedMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $previousRetentionMinor;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $previousAdvanceRecoveredMinor = 0;

    #[ORM\Column(type: Types::BIGINT)]
    private int $claimedMinor = 0;

    /** Value of materials delivered to site but not yet built in, as claimed and as certified (current, not cumulative). */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $materialsClaimedMinor = 0;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $materialsCertifiedMinor = null;

    /** Advance recovered to date (cumulative), set on certification. */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $advanceRecoveredMinor = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $certifiedMinor = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $retentionMinor = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $netDueMinor = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $certificateReference = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $certifierName = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $certifiedOn = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $certificationRecordedBy = null;

    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Invoice $invoice = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Project $project, int $number, User $createdBy, string $currency, int $retentionBp, int $previousCertifiedMinor, int $previousRetentionMinor, int $previousAdvanceRecoveredMinor = 0)
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('Payment application numbers start at 1.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->createdBy = $createdBy;
        $this->currency = $currency;
        $this->retentionBp = $retentionBp;
        $this->previousCertifiedMinor = $previousCertifiedMinor;
        $this->previousRetentionMinor = $previousRetentionMinor;
        $this->previousAdvanceRecoveredMinor = $previousAdvanceRecoveredMinor;
        $this->periodEnd = new \DateTimeImmutable('today');
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('PA-%03d', $this->number); }
    public function getPeriodEnd(): \DateTimeImmutable { return $this->periodEnd; }
    public function getStatus(): string { return $this->status; }
    public function getCurrency(): string { return $this->currency; }
    public function getRetentionBp(): int { return $this->retentionBp; }
    /** @return list<array{item_id: int, code: string, description: string, item_amount_minor: int, previous_certified_minor: int, claimed_cumulative_minor: int, certified_cumulative_minor: int|null}> */
    public function getLines(): array { return $this->lines; }
    public function getPreviousCertifiedMinor(): int { return $this->previousCertifiedMinor; }
    public function getPreviousRetentionMinor(): int { return $this->previousRetentionMinor; }
    public function getClaimedMinor(): int { return $this->claimedMinor; }
    public function getMaterialsClaimedMinor(): int { return $this->materialsClaimedMinor; }
    public function getMaterialsCertifiedMinor(): ?int { return $this->materialsCertifiedMinor; }

    public function claimMaterials(int $valueMinor): static
    {
        $this->requireStatus('draft', 'Only a draft payment application can be changed.');
        if ($valueMinor < 0) {
            throw new \InvalidArgumentException('Materials on site cannot be negative.');
        }
        $this->materialsClaimedMinor = $valueMinor;
        $this->claimedMinor = array_sum(array_column($this->lines, 'claimed_cumulative_minor')) + $valueMinor;

        return $this;
    }

    public function getPreviousAdvanceRecoveredMinor(): int { return $this->previousAdvanceRecoveredMinor; }
    public function getAdvanceRecoveredMinor(): ?int { return $this->advanceRecoveredMinor; }
    public function getCertifiedMinor(): ?int { return $this->certifiedMinor; }
    public function getRetentionMinor(): ?int { return $this->retentionMinor; }
    public function getNetDueMinor(): ?int { return $this->netDueMinor; }
    public function getCertificateReference(): ?string { return $this->certificateReference; }
    public function getCertifierName(): ?string { return $this->certifierName; }
    public function getCertifiedOn(): ?\DateTimeImmutable { return $this->certifiedOn; }
    public function getCertificationRecordedBy(): ?User { return $this->certificationRecordedBy; }
    public function getInvoice(): ?Invoice { return $this->invoice; }
    public function getCreatedBy(): User { return $this->createdBy; }
    public function getSubmittedAt(): ?\DateTimeImmutable { return $this->submittedAt; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isCertified(): bool { return in_array($this->status, ['certified', 'invoiced'], true); }

    /** @param list<array{item_id: int, code: string, description: string, item_amount_minor: int, previous_certified_minor: int, claimed_cumulative_minor: int, certified_cumulative_minor: int|null}> $lines */
    public function claim(\DateTimeImmutable $periodEnd, array $lines): static
    {
        $this->requireStatus('draft', 'Only a draft payment application can be changed.');
        if ($lines === []) {
            throw new \InvalidArgumentException('A payment application needs at least one contract item.');
        }
        $this->periodEnd = $periodEnd;
        $this->lines = $lines;
        $this->claimedMinor = array_sum(array_column($lines, 'claimed_cumulative_minor')) + $this->materialsClaimedMinor;
        $this->touch();

        return $this;
    }

    public function submit(): static
    {
        $this->requireStatus('draft', 'Only a draft payment application can be submitted.');
        $this->status = 'submitted';
        $this->submittedAt = new \DateTimeImmutable();
        $this->touch();

        return $this;
    }

    public function returnToDraft(): static
    {
        $this->requireStatus('submitted', 'Only a submitted payment application can be returned to draft.');
        $this->status = 'draft';
        $this->touch();

        return $this;
    }

    /**
     * @param array<int, int> $certifiedByItem cumulative certified amount per contract item id
     */
    public function certify(array $certifiedByItem, int $retentionMinor, string $reference, string $certifierName, \DateTimeImmutable $certifiedOn, User $recordedBy, int $advanceRecoveredMinor = 0, ?int $materialsMinor = null): static
    {
        $this->requireStatus('submitted', 'Only a submitted payment application can be certified.');
        $lines = [];
        foreach ($this->lines as $line) {
            if (!array_key_exists($line['item_id'], $certifiedByItem)) {
                throw new \InvalidArgumentException(sprintf('Give the certified amount for item %s.', $line['code']));
            }
            $line['certified_cumulative_minor'] = $certifiedByItem[$line['item_id']];
            $lines[] = $line;
        }
        $materials = $materialsMinor ?? $this->materialsClaimedMinor;
        if ($materials < 0) {
            throw new \InvalidArgumentException('Materials on site cannot be negative.');
        }
        $this->materialsCertifiedMinor = $materials;
        $certified = array_sum(array_column($lines, 'certified_cumulative_minor')) + $materials;
        if ($certified < 0 || $retentionMinor < 0 || $retentionMinor > $certified) {
            throw new \InvalidArgumentException('The certified value to date cannot be negative.');
        }
        if ($advanceRecoveredMinor < $this->previousAdvanceRecoveredMinor) {
            throw new \InvalidArgumentException('Advance recovered to date cannot fall below what was recovered before.');
        }
        $this->advanceRecoveredMinor = $advanceRecoveredMinor;
        $this->lines = $lines;
        $this->certifiedMinor = $certified;
        $this->retentionMinor = $retentionMinor;
        $this->netDueMinor = ($certified - $retentionMinor - $advanceRecoveredMinor) - ($this->previousCertifiedMinor - $this->previousRetentionMinor - $this->previousAdvanceRecoveredMinor);
        $this->certificateReference = $reference;
        $this->certifierName = $certifierName;
        $this->certifiedOn = $certifiedOn;
        $this->certificationRecordedBy = $recordedBy;
        $this->status = 'certified';
        $this->touch();

        return $this;
    }

    public function markInvoiced(Invoice $invoice): static
    {
        $this->requireStatus('certified', 'Only a certified payment application can be invoiced.');
        if (($this->netDueMinor ?? 0) <= 0) {
            throw new \DomainException('This certificate adds nothing to invoice.');
        }
        $this->invoice = $invoice;
        $this->status = 'invoiced';
        $this->touch();

        return $this;
    }

    /** The draft invoice was discarded: the certificate can be invoiced again. */
    public function releaseInvoice(): static
    {
        $this->requireStatus('invoiced', 'The payment application is not invoiced.');
        $this->invoice = null;
        $this->status = 'certified';
        $this->touch();

        return $this;
    }

    /** Certified with a positive amount that has not been invoiced yet. */
    public function awaitsInvoice(): bool
    {
        return $this->status === 'certified' && ($this->netDueMinor ?? 0) > 0;
    }

    private function requireStatus(string $status, string $message): void
    {
        if ($this->status !== $status) {
            throw new \DomainException($message);
        }
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
