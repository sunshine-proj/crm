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
