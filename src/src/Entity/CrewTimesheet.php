<?php

namespace App\Entity;

use App\Repository\CrewTimesheetRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A foreman's crew sheet for one project day: who worked how long on which task. Recording it creates one pending
 * time entry per row, in the worker's name and at the worker's cost rate, for the usual approval; the sheet keeps
 * who recorded them.
 */
#[ORM\Entity(repositoryClass: CrewTimesheetRepository::class)]
#[ORM\Table(name: 'crew_timesheet')]
#[ORM\Index(columns: ['project_id', 'work_date'], name: 'idx_crew_timesheet_project_date')]
class CrewTimesheet
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $workDate;

    #[ORM\Column(length: 255)]
    private string $description;

    /** @var list<array{time_entry_id: int, user_id: int, user_email: string, task_id: int|null, minutes: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $rows = [];

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, \DateTimeImmutable $workDate, string $description, User $recordedBy)
    {
        $this->project = $project;
        $this->workDate = $workDate;
        $this->description = trim($description);
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    /** @param list<TimeEntry> $entries persisted entries created from this sheet */
    public function record(array $entries): static
    {
        $this->rows = array_map(static fn (TimeEntry $entry): array => [
            'time_entry_id' => (int) $entry->getId(),
            'user_id' => (int) $entry->getUser()->getId(),
            'user_email' => $entry->getUser()->getUserIdentifier(),
            'task_id' => $entry->getTask()?->getId(),
            'minutes' => $entry->getDurationMinutes(),
        ], $entries);

        return $this;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getWorkDate(): \DateTimeImmutable { return $this->workDate; }
    public function getDescription(): string { return $this->description; }
    /** @return list<array{time_entry_id: int, user_id: int, user_email: string, task_id: int|null, minutes: int}> */
    public function getRows(): array { return $this->rows; }
    public function getTotalMinutes(): int { return array_sum(array_column($this->rows, 'minutes')); }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
