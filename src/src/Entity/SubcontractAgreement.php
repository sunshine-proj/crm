<?php

namespace App\Entity;

use App\Repository\SubcontractAgreementRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A subcontract on a construction project with a supplier, charged to one cost code in the contract currency. Its
 * value is committed cost; approved claims turn it into actual cost. Closing it releases the uncommitted rest.
 */
#[ORM\Entity(repositoryClass: SubcontractAgreementRepository::class)]
#[ORM\Table(name: 'subcontract_agreement')]
#[ORM\UniqueConstraint(name: 'uniq_subcontract_number', columns: ['project_id', 'number'])]
#[ORM\Index(columns: ['supplier_id'], name: 'idx_subcontract_supplier')]
#[ORM\Index(columns: ['cost_code_id'], name: 'idx_subcontract_cost_code')]
class SubcontractAgreement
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

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Supplier $supplier;

    #[ORM\ManyToOne(targetEntity: CostCode::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private CostCode $costCode;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $scope;

    #[ORM\Column(type: Types::BIGINT)]
    private int $valueMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column]
    private int $retentionBp;

    #[ORM\Column(length: 16)]
    private string $status = 'active';

    #[ORM\Column(nullable: true)]
    private ?int $paymentTermsDays = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endDate = null;

    /** @var list<array{cost_code_id: int, value_minor: int}> value per cost code when the subcontract spans several; empty: all on the cost code */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $costSplit = [];

    /** @var list<string> SubcontractorDocument kinds that must be valid before claims are approved or billed */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $requiredDocuments = [];

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Project $project, int $number, Supplier $supplier, CostCode $costCode, string $title, string $scope, int $valueMinor, string $currency, int $retentionBp, User $createdBy)
    {
        if ($costCode->getProject()->getId() !== $project->getId()) {
            throw new \InvalidArgumentException('The cost code belongs to another project.');
        }
        if ($retentionBp < 0 || $retentionBp > 2_000) {
            throw new \InvalidArgumentException('Retention must be between 0% and 20%.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->supplier = $supplier;
        $this->costCode = $costCode;
        $this->currency = $currency;
        $this->retentionBp = $retentionBp;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
        $this->describe($title, $scope);
        $this->revalue($valueMinor, 0);
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('SC-%03d', $this->number); }
    public function getSupplier(): Supplier { return $this->supplier; }
    public function getCostCode(): CostCode { return $this->costCode; }
    public function getTitle(): string { return $this->title; }
    public function getScope(): string { return $this->scope; }
    public function getValueMinor(): int { return $this->valueMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getRetentionBp(): int { return $this->retentionBp; }
    public function getStatus(): string { return $this->status; }
    public function isActive(): bool { return $this->status === 'active'; }
    public function getCreatedBy(): User { return $this->createdBy; }
    /** @return list<string> */
    public function getRequiredDocuments(): array { return $this->requiredDocuments; }
    public function getPaymentTermsDays(): ?int { return $this->paymentTermsDays; }
    public function getStartDate(): ?\DateTimeImmutable { return $this->startDate; }
    public function getEndDate(): ?\DateTimeImmutable { return $this->endDate; }
    /** @return list<array{cost_code_id: int, value_minor: int}> */
    public function getCostSplit(): array { return $this->costSplit; }

    /** @return list<array{cost_code_id: int, value_minor: int}> the split, or everything on the main cost code */
    public function effectiveSplit(): array
    {
        return $this->costSplit !== [] ? $this->costSplit : [['cost_code_id' => (int) $this->costCode->getId(), 'value_minor' => $this->valueMinor]];
    }

    public function setTerms(?int $paymentTermsDays, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end): static
    {
        if (($paymentTermsDays !== null && ($paymentTermsDays < 0 || $paymentTermsDays > 365)) || ($start !== null && $end !== null && $end < $start)) {
            throw new \InvalidArgumentException('Payment terms are 0 to 365 days, and the subcontract ends on or after it starts.');
        }
        $this->paymentTermsDays = $paymentTermsDays;
        $this->startDate = $start;
        $this->endDate = $end;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /**
     * Spreads the subcontract value over cost codes of the project; the lines must add up to the value.
     *
     * @param list<array{cost_code: CostCode, value_minor: int}> $lines empty for a single cost code
     */
    public function split(array $lines): static
    {
        if ($lines === []) {
            $this->costSplit = [];

            return $this;
        }
        $seen = [];
        $total = 0;
        foreach ($lines as $line) {
            if ($line['cost_code']->getProject()->getId() !== $this->project->getId() || $line['value_minor'] < 1 || isset($seen[$line['cost_code']->getId()])) {
                throw new \InvalidArgumentException('Split over distinct cost codes of this project with positive values.');
            }
            $seen[$line['cost_code']->getId()] = true;
            $total += $line['value_minor'];
        }
        if ($total !== $this->valueMinor) {
            throw new \InvalidArgumentException('The split must add up to the subcontract value.');
        }
        $this->costSplit = array_map(static fn (array $line): array => ['cost_code_id' => (int) $line['cost_code']->getId(), 'value_minor' => $line['value_minor']], $lines);

        return $this;
    }

    /** A variation changes the value; with a split, the change lands on the main cost code's line. */
    public function vary(int $deltaMinor, int $approvedToDateMinor): static
    {
        $this->setValue($this->valueMinor + $deltaMinor, $approvedToDateMinor);
        if ($this->costSplit !== []) {
            $main = (int) $this->costCode->getId();
            $found = false;
            foreach ($this->costSplit as $index => $line) {
                if ($line['cost_code_id'] === $main) {
                    $this->costSplit[$index]['value_minor'] += $deltaMinor;
                    $found = true;
                }
            }
            if (!$found) {
                $this->costSplit[] = ['cost_code_id' => $main, 'value_minor' => $deltaMinor];
            }
            if (min(array_column($this->costSplit, 'value_minor')) < 0) {
                throw new \DomainException('The variation would make a cost code line of the split negative.');
            }
            $this->costSplit = array_values(array_filter($this->costSplit, static fn (array $line): bool => $line['value_minor'] > 0));
        }

        return $this;
    }

    /** @param list<string> $kinds */
    public function requireDocuments(array $kinds): static
    {
        foreach ($kinds as $kind) {
            if (!in_array($kind, SubcontractorDocument::KINDS, true)) {
                throw new \InvalidArgumentException('Required documents must be chosen from '.implode(', ', SubcontractorDocument::KINDS).'.');
            }
        }
        $kinds = array_values(array_unique($kinds));
        sort($kinds);
        $this->requiredDocuments = $kinds;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function describe(string $title, string $scope): static
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255 || mb_strlen($scope) > 10_000) {
            throw new \InvalidArgumentException('A subcontract needs a title of up to 255 characters and a scope of up to 10000.');
        }
        $this->title = $title;
        $this->scope = trim($scope);
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /** Changes the subcontract value; it cannot drop below what has already been approved. */
    public function revalue(int $valueMinor, int $approvedToDateMinor): static
    {
        if ($this->costSplit !== [] && $valueMinor !== $this->valueMinor) {
            throw new \DomainException('This subcontract is split over cost codes: change its value with a variation or a new split.');
        }

        return $this->setValue($valueMinor, $approvedToDateMinor);
    }

    private function setValue(int $valueMinor, int $approvedToDateMinor): static
    {
        if (!$this->isActive()) {
            throw new \DomainException('A closed subcontract cannot be changed.');
        }
        if ($valueMinor < 1) {
            throw new \InvalidArgumentException('The subcontract value must be positive.');
        }
        if ($valueMinor < $approvedToDateMinor) {
            throw new \DomainException('The subcontract value cannot drop below the claims already approved.');
        }
        $this->valueMinor = $valueMinor;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function close(): static
    {
        if (!$this->isActive()) {
            throw new \DomainException('The subcontract is already closed.');
        }
        $this->status = 'closed';
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
