<?php

namespace App\Entity;

use App\Repository\CostForecastEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Append-only history of the forecast to complete of a cost code: every change, who made it and when. */
#[ORM\Entity(repositoryClass: CostForecastEntryRepository::class)]
#[ORM\Table(name: 'cost_forecast_entry')]
#[ORM\Index(columns: ['cost_code_id', 'recorded_at'], name: 'idx_cost_forecast_entry_code')]
class CostForecastEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CostCode::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CostCode $costCode;

    /** Null: back to the default (rest of the budget). */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $toCompleteMinor;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $previousMinor;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $recordedAt;

    public function __construct(CostCode $costCode, ?int $previousMinor, ?int $toCompleteMinor, User $recordedBy)
    {
        $this->costCode = $costCode;
        $this->previousMinor = $previousMinor;
        $this->toCompleteMinor = $toCompleteMinor;
        $this->recordedBy = $recordedBy;
        $this->recordedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCostCode(): CostCode { return $this->costCode; }
    public function getToCompleteMinor(): ?int { return $this->toCompleteMinor; }
    public function getPreviousMinor(): ?int { return $this->previousMinor; }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function getRecordedAt(): \DateTimeImmutable { return $this->recordedAt; }
}
