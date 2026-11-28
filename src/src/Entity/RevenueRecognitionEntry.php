<?php

namespace App\Entity;

use App\Repository\RevenueRecognitionEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A revenue recognition run of a construction contract (cost-to-cost): earned revenue and certified value at the
 * date, the resulting work-in-progress position (earned − certified) and the change against the previous run, which
 * is posted to contract WIP against revenue. Append-only.
 */
#[ORM\Entity(repositoryClass: RevenueRecognitionEntryRepository::class)]
#[ORM\Table(name: 'revenue_recognition_entry')]
#[ORM\Index(columns: ['project_id', 'as_of'], name: 'idx_revenue_recognition_project')]
class RevenueRecognitionEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $asOf;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(nullable: true)]
    private ?int $percentCompleteBp;

    #[ORM\Column(type: Types::BIGINT)]
    private int $earnedMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $certifiedMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $positionMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $changeMinor;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, \DateTimeImmutable $asOf, string $currency, ?int $percentCompleteBp, int $earnedMinor, int $certifiedMinor, int $previousPositionMinor, User $createdBy)
    {
        $this->project = $project;
        $this->asOf = $asOf;
        $this->currency = $currency;
        $this->percentCompleteBp = $percentCompleteBp;
        $this->earnedMinor = $earnedMinor;
        $this->certifiedMinor = $certifiedMinor;
        $this->positionMinor = $earnedMinor - $certifiedMinor;
        $this->changeMinor = $this->positionMinor - $previousPositionMinor;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getAsOf(): \DateTimeImmutable { return $this->asOf; }
    public function getCurrency(): string { return $this->currency; }
    public function getPercentCompleteBp(): ?int { return $this->percentCompleteBp; }
    public function getEarnedMinor(): int { return $this->earnedMinor; }
    public function getCertifiedMinor(): int { return $this->certifiedMinor; }
    public function getPositionMinor(): int { return $this->positionMinor; }
    public function getChangeMinor(): int { return $this->changeMinor; }
    public function getCreatedBy(): User { return $this->createdBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
