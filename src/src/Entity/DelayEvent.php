<?php

namespace App\Entity;

use App\Repository\DelayEventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A delay to the works (DL-001…) with its cause, period and evidence, and the extension of time claimed and granted.
 * A granted delay can be linked to the change order that carries its time impact.
 */
#[ORM\Entity(repositoryClass: DelayEventRepository::class)]
#[ORM\Table(name: 'delay_event')]
#[ORM\UniqueConstraint(name: 'uniq_delay_event_number', columns: ['project_id', 'number'])]
class DelayEvent
{
    public const CAUSES = ['client', 'design', 'weather', 'subcontractor', 'authority', 'supply', 'other'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 16)]
    private string $cause;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startDate;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endDate = null;

    #[ORM\Column(type: Types::TEXT)]
    private string $evidence;

    #[ORM\Column]
    private int $daysClaimed = 0;

    #[ORM\Column(nullable: true)]
    private ?int $daysGranted = null;

    #[ORM\Column(length: 12)]
    private string $status = 'open';

    #[ORM\ManyToOne(targetEntity: ChangeOrder::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?ChangeOrder $changeOrder = null;

    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $decisionNote = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    public function __construct(Project $project, int $number, string $title, string $cause, \DateTimeImmutable $startDate, string $evidence, User $recordedBy)
    {
        $title = trim($title);
        $evidence = trim($evidence);
        if ($title === '' || mb_strlen($title) > 255 || !in_array($cause, self::CAUSES, true) || $evidence === '' || mb_strlen($evidence) > 20_000) {
            throw new \InvalidArgumentException('A delay needs a title, a cause and the evidence (records, notices, photos).');
        }
        $this->project = $project;
        $this->number = $number;
        $this->title = $title;
        $this->cause = $cause;
        $this->startDate = $startDate;
        $this->evidence = $evidence;
        $this->recordedBy = $recordedBy;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getReference(): string { return sprintf('DL-%03d', $this->number); }
    public function getTitle(): string { return $this->title; }
    public function getCause(): string { return $this->cause; }
    public function getStartDate(): \DateTimeImmutable { return $this->startDate; }
    public function getEndDate(): ?\DateTimeImmutable { return $this->endDate; }
    public function getEvidence(): string { return $this->evidence; }
    public function getDaysClaimed(): int { return $this->daysClaimed; }
    public function getDaysGranted(): ?int { return $this->daysGranted; }
    public function getStatus(): string { return $this->status; }
    public function getChangeOrder(): ?ChangeOrder { return $this->changeOrder; }
    public function getDecisionNote(): ?string { return $this->decisionNote; }
    public function getRecordedBy(): User { return $this->recordedBy; }

    /** The delay has ended: claim an extension of time. */
    public function claim(\DateTimeImmutable $endDate, int $daysClaimed): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('Only an open delay can be claimed.');
        }
        if ($endDate < $this->startDate || $daysClaimed < 0 || $daysClaimed > (int) $this->startDate->diff($endDate)->days + 1) {
            throw new \InvalidArgumentException('The delay ends on or after it starts, and the claim cannot exceed its calendar days.');
        }
        $this->endDate = $endDate;
        $this->daysClaimed = $daysClaimed;
        $this->status = 'claimed';

        return $this;
    }

    public function decide(int $daysGranted, string $note, ?ChangeOrder $changeOrder): static
    {
        if ($this->status !== 'claimed') {
            throw new \DomainException('Only a claimed delay can be decided.');
        }
        if ($daysGranted < 0 || $daysGranted > $this->daysClaimed) {
            throw new \InvalidArgumentException('Granted days lie between zero and the days claimed.');
        }
        $note = trim($note);
        if ($daysGranted < $this->daysClaimed && $note === '') {
            throw new \InvalidArgumentException('Explain why fewer days were granted.');
        }
        if ($changeOrder !== null && $changeOrder->getProject()->getId() !== $this->project->getId()) {
            throw new \InvalidArgumentException('The change order belongs to another project.');
        }
        $this->daysGranted = $daysGranted;
        $this->decisionNote = $note === '' ? null : mb_substr($note, 0, 1000);
        $this->changeOrder = $changeOrder;
        $this->status = $daysGranted > 0 ? 'granted' : 'rejected';

        return $this;
    }
}
