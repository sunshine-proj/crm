<?php

namespace App\Entity;

use App\Repository\EquipmentUsageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Hours a machine worked on a project on one day, charged at the internal rate valid then (snapshot) to the project
 * and optionally to a cost code, where it counts as actual equipment cost.
 */
#[ORM\Entity(repositoryClass: EquipmentUsageRepository::class)]
#[ORM\Table(name: 'equipment_usage')]
#[ORM\Index(columns: ['project_id', 'work_date'], name: 'idx_equipment_usage_project')]
#[ORM\Index(columns: ['equipment_id', 'work_date'], name: 'idx_equipment_usage_equipment')]
class EquipmentUsage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Equipment::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Equipment $equipment;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\ManyToOne(targetEntity: CostCode::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CostCode $costCode;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $workDate;

    /** Operating time in tenths of an hour. */
    #[ORM\Column]
    private int $hoursTenths;

    #[ORM\Column(type: Types::BIGINT)]
    private int $chargeMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 255)]
    private string $note;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Equipment $equipment, Project $project, ?CostCode $costCode, \DateTimeImmutable $workDate, int $hoursTenths, string $note, User $recordedBy)
    {
        if ($hoursTenths < 1 || $hoursTenths > 240) {
            throw new \InvalidArgumentException('Operating hours must be between 0.1 and 24 per day.');
        }
        if ($costCode !== null && $costCode->getProject()->getId() !== $project->getId()) {
            throw new \InvalidArgumentException('The cost code belongs to another project.');
        }
        $this->equipment = $equipment;
        $this->project = $project;
        $this->costCode = $costCode;
        $this->workDate = $workDate;
        $this->hoursTenths = $hoursTenths;
        // Charge = hourly rate × tenths / 10, rounded half up (rate ≤ 1e8 minor, so the product fits).
        $this->chargeMinor = intdiv($equipment->getChargeRateMinor() * $hoursTenths + 5, 10);
        $this->currency = $equipment->getCurrency();
        $this->note = mb_substr(trim($note), 0, 255);
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getEquipment(): Equipment { return $this->equipment; }
    public function getProject(): Project { return $this->project; }
    public function getCostCode(): ?CostCode { return $this->costCode; }
    public function getWorkDate(): \DateTimeImmutable { return $this->workDate; }
    public function getHoursTenths(): int { return $this->hoursTenths; }
    public function getChargeMinor(): int { return $this->chargeMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getNote(): string { return $this->note; }
    public function getRecordedBy(): User { return $this->recordedBy; }
}
