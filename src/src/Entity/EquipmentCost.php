<?php

namespace App\Entity;

use App\Repository\EquipmentCostRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Running cost of a machine: fuel, repair, maintenance or a hire invoice. A cost charged to a project (and
 * optionally a cost code) counts as actual equipment cost there; otherwise it stays an equipment overhead.
 */
#[ORM\Entity(repositoryClass: EquipmentCostRepository::class)]
#[ORM\Table(name: 'equipment_cost')]
#[ORM\Index(columns: ['equipment_id', 'cost_date'], name: 'idx_equipment_cost_equipment')]
#[ORM\Index(columns: ['project_id'], name: 'idx_equipment_cost_project')]
class EquipmentCost
{
    public const KINDS = ['fuel', 'repair', 'maintenance', 'hire'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Equipment::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Equipment $equipment;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $costDate;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 255)]
    private string $description;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Project $project;

    #[ORM\ManyToOne(targetEntity: CostCode::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CostCode $costCode;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Equipment $equipment, string $kind, \DateTimeImmutable $costDate, int $amountMinor, string $description, ?Project $project, ?CostCode $costCode, User $recordedBy)
    {
        $description = trim($description);
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Cost kind must be fuel, repair, maintenance or hire.');
        }
        if ($amountMinor < 1 || $description === '' || mb_strlen($description) > 255) {
            throw new \InvalidArgumentException('An equipment cost needs a positive amount and a description.');
        }
        if ($costCode !== null && ($project === null || $costCode->getProject()->getId() !== $project->getId())) {
            throw new \InvalidArgumentException('The cost code belongs to another project.');
        }
        $this->equipment = $equipment;
        $this->kind = $kind;
        $this->costDate = $costDate;
        $this->amountMinor = $amountMinor;
        $this->currency = $equipment->getCurrency();
        $this->description = $description;
        $this->project = $project;
        $this->costCode = $costCode;
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getEquipment(): Equipment { return $this->equipment; }
    public function getKind(): string { return $this->kind; }
    public function getCostDate(): \DateTimeImmutable { return $this->costDate; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getDescription(): string { return $this->description; }
    public function getProject(): ?Project { return $this->project; }
    public function getCostCode(): ?CostCode { return $this->costCode; }
    public function getRecordedBy(): User { return $this->recordedBy; }
}
