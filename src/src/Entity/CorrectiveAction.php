<?php

namespace App\Entity;

use App\Repository\CorrectiveActionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A corrective action of an incident or an inspection, assigned to a person with a deadline; done with a note. */
#[ORM\Entity(repositoryClass: CorrectiveActionRepository::class)]
#[ORM\Table(name: 'corrective_action')]
#[ORM\Index(columns: ['assignee_id', 'status'], name: 'idx_corrective_action_assignee')]
class CorrectiveAction
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\ManyToOne(targetEntity: Incident::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Incident $incident;

    #[ORM\ManyToOne(targetEntity: Inspection::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Inspection $inspection;

    #[ORM\Column(length: 500)]
    private string $description;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $assignee;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueDate;

    #[ORM\Column(length: 8)]
    private string $status = 'open';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $doneNote = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, ?Incident $incident, ?Inspection $inspection, string $description, User $assignee, \DateTimeImmutable $dueDate)
    {
        $description = trim($description);
        if (($incident === null) === ($inspection === null)) {
            throw new \InvalidArgumentException('A corrective action belongs to one incident or one inspection.');
        }
        if ($description === '' || mb_strlen($description) > 500) {
            throw new \InvalidArgumentException('Describe the action (up to 500 characters).');
        }
        $this->project = $project;
        $this->incident = $incident;
        $this->inspection = $inspection;
        $this->description = $description;
        $this->assignee = $assignee;
        $this->dueDate = $dueDate;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getIncident(): ?Incident { return $this->incident; }
    public function getInspection(): ?Inspection { return $this->inspection; }
    public function getDescription(): string { return $this->description; }
    public function getAssignee(): User { return $this->assignee; }
    public function getDueDate(): \DateTimeImmutable { return $this->dueDate; }
    public function getStatus(): string { return $this->status; }
    public function getDoneNote(): ?string { return $this->doneNote; }
    public function getDoneAt(): ?\DateTimeImmutable { return $this->doneAt; }
    public function isOverdueOn(\DateTimeImmutable $day): bool { return $this->status === 'open' && $this->dueDate < $day->setTime(0, 0); }

    public function complete(string $note): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('The action is already done.');
        }
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) {
            throw new \InvalidArgumentException('Say what was done.');
        }
        $this->status = 'done';
        $this->doneNote = $note;
        $this->doneAt = new \DateTimeImmutable();

        return $this;
    }
}
