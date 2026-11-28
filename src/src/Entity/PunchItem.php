<?php

namespace App\Entity;

use App\Repository\PunchItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A defect on the punch (snag) list (D-001…): where it is, who must fix it (a subcontractor or the own team) and by
 * when. Lifecycle open → ready for inspection → closed with evidence; inspection can send it back. Items raised after
 * practical completion belong to the defects liability period.
 */
#[ORM\Entity(repositoryClass: PunchItemRepository::class)]
#[ORM\Table(name: 'punch_item')]
#[ORM\UniqueConstraint(name: 'uniq_punch_item_number', columns: ['project_id', 'number'])]
#[ORM\Index(columns: ['project_id', 'status'], name: 'idx_punch_item_project_status')]
#[ORM\Index(columns: ['supplier_id'], name: 'idx_punch_item_supplier')]
class PunchItem
{
    public const STATUSES = ['open', 'ready_for_inspection', 'closed'];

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

    #[ORM\Column(type: Types::TEXT)]
    private string $description;

    #[ORM\Column(length: 180)]
    private string $location;

    /** Subcontractor responsible for the fix; null: the own team. */
    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(name: 'supplier_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Supplier $responsible = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $dueDate = null;

    /** Optional pin on a drawing: position in basis points of the sheet width and height from the top left. */
    #[ORM\ManyToOne(targetEntity: Drawing::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Drawing $drawing = null;

    #[ORM\Column(nullable: true)]
    private ?int $pinXBp = null;

    #[ORM\Column(nullable: true)]
    private ?int $pinYBp = null;

    #[ORM\Column(length: 24)]
    private string $status = 'open';

    #[ORM\Column]
    private bool $defectsPeriod;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $evidence = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $raisedBy;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $closedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Project $project, int $number, User $raisedBy, bool $defectsPeriod)
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('Punch item numbers start at 1.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->raisedBy = $raisedBy;
        $this->defectsPeriod = $defectsPeriod;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('D-%03d', $this->number); }
    public function getTitle(): string { return $this->title; }
    public function getDescription(): string { return $this->description; }
    public function getLocation(): string { return $this->location; }
    public function getResponsible(): ?Supplier { return $this->responsible; }
    public function getDueDate(): ?\DateTimeImmutable { return $this->dueDate; }
    public function getStatus(): string { return $this->status; }
    public function isDefectsPeriod(): bool { return $this->defectsPeriod; }
    public function getDrawing(): ?Drawing { return $this->drawing; }
    public function getPinXBp(): ?int { return $this->pinXBp; }
    public function getPinYBp(): ?int { return $this->pinYBp; }

    public function pin(?Drawing $drawing, ?int $xBp, ?int $yBp): static
    {
        if ($drawing === null) {
            $this->drawing = null;
            $this->pinXBp = $this->pinYBp = null;

            return $this;
        }
        if ($drawing->getProject()->getId() !== $this->project->getId() || $xBp === null || $yBp === null || $xBp < 0 || $xBp > 10_000 || $yBp < 0 || $yBp > 10_000) {
            throw new \InvalidArgumentException('Pin the defect on a drawing of this project, within the sheet.');
        }
        $this->drawing = $drawing;
        $this->pinXBp = $xBp;
        $this->pinYBp = $yBp;

        return $this;
    }
    public function getEvidence(): ?string { return $this->evidence; }
    public function getRaisedBy(): User { return $this->raisedBy; }
    public function getClosedBy(): ?User { return $this->closedBy; }
    public function getClosedAt(): ?\DateTimeImmutable { return $this->closedAt; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isOverdueOn(\DateTimeImmutable $day): bool { return $this->status !== 'closed' && $this->dueDate !== null && $this->dueDate < $day->setTime(0, 0); }

    public function describe(string $title, string $description, string $location, ?Supplier $responsible, ?\DateTimeImmutable $dueDate): static
    {
        if ($this->status === 'closed') {
            throw new \DomainException('A closed punch item cannot be edited; reopen it first.');
        }
        $title = trim($title);
        $location = trim($location);
        if ($title === '' || mb_strlen($title) > 255 || $location === '' || mb_strlen($location) > 180 || mb_strlen($description) > 10_000) {
            throw new \InvalidArgumentException('A punch item needs a title (up to 255 characters) and a location (up to 180).');
        }
        $this->title = $title;
        $this->description = trim($description);
        $this->location = $location;
        $this->responsible = $responsible;
        $this->dueDate = $dueDate;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function markReady(): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('Only an open punch item can be marked ready for inspection.');
        }
        $this->status = 'ready_for_inspection';
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /** Inspection passed: close with evidence (what was checked, photo or document reference). */
    public function close(string $evidence, User $by): static
    {
        if ($this->status !== 'ready_for_inspection') {
            throw new \DomainException('Mark the punch item ready for inspection before closing it.');
        }
        $evidence = trim($evidence);
        if ($evidence === '' || mb_strlen($evidence) > 5_000) {
            throw new \InvalidArgumentException('Record the closing evidence: what was inspected and found fixed.');
        }
        $this->status = 'closed';
        $this->evidence = $evidence;
        $this->closedBy = $by;
        $this->closedAt = new \DateTimeImmutable();
        $this->updatedAt = $this->closedAt;

        return $this;
    }

    /** Inspection failed, or the defect came back: open again. */
    public function reopen(string $reason): static
    {
        if ($this->status === 'open') {
            throw new \DomainException('The punch item is already open.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2_000) {
            throw new \InvalidArgumentException('Say why the punch item is reopened.');
        }
        $this->description = mb_substr(trim($this->description."\n\nReopened: ".$reason), 0, 12_000);
        $this->status = 'open';
        $this->evidence = null;
        $this->closedBy = null;
        $this->closedAt = null;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
