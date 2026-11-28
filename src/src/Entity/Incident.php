<?php

namespace App\Entity;

use App\Repository\IncidentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An incident, near miss or dangerous occurrence on a site (INC-001…). Anyone may report one; safety staff investigate
 * (root cause, findings), set corrective actions, and close it once every action is done.
 */
#[ORM\Entity(repositoryClass: IncidentRepository::class)]
#[ORM\Table(name: 'incident')]
#[ORM\UniqueConstraint(name: 'uniq_incident_number', columns: ['project_id', 'number'])]
#[ORM\Index(columns: ['project_id', 'status'], name: 'idx_incident_project_status')]
class Incident
{
    public const KINDS = ['incident', 'near_miss', 'dangerous_occurrence'];
    public const SEVERITIES = ['none', 'first_aid', 'medical', 'lost_time', 'major'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(length: 24)]
    private string $kind;

    #[ORM\Column(length: 16)]
    private string $severity;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $occurredAt;

    #[ORM\Column(length: 180)]
    private string $location;

    #[ORM\Column(type: Types::TEXT)]
    private string $description;

    #[ORM\Column(length: 16)]
    private string $status = 'open';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $rootCause = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $findings = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $reportedBy;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $closedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, int $number, string $kind, string $severity, \DateTimeImmutable $occurredAt, string $location, string $description, User $reportedBy)
    {
        $location = trim($location);
        $description = trim($description);
        if (!in_array($kind, self::KINDS, true) || !in_array($severity, self::SEVERITIES, true)) {
            throw new \InvalidArgumentException('Choose the kind (incident, near miss, dangerous occurrence) and severity.');
        }
        if ($kind === 'near_miss' && $severity !== 'none') {
            throw new \InvalidArgumentException('A near miss has no injury; report it as an incident instead.');
        }
        if ($location === '' || mb_strlen($location) > 180 || $description === '' || mb_strlen($description) > 10_000) {
            throw new \InvalidArgumentException('Describe what happened and where.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->kind = $kind;
        $this->severity = $severity;
        $this->occurredAt = $occurredAt;
        $this->location = $location;
        $this->description = $description;
        $this->reportedBy = $reportedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('INC-%03d', $this->number); }
    public function getKind(): string { return $this->kind; }
    public function getSeverity(): string { return $this->severity; }
    public function getOccurredAt(): \DateTimeImmutable { return $this->occurredAt; }
    public function getLocation(): string { return $this->location; }
    public function getDescription(): string { return $this->description; }
    public function getStatus(): string { return $this->status; }
    public function getRootCause(): ?string { return $this->rootCause; }
    public function getFindings(): ?string { return $this->findings; }
    public function getReportedBy(): User { return $this->reportedBy; }
    public function getClosedBy(): ?User { return $this->closedBy; }
    public function getClosedAt(): ?\DateTimeImmutable { return $this->closedAt; }

    public function investigate(string $rootCause, string $findings): static
    {
        if ($this->status === 'closed') {
            throw new \DomainException('A closed incident cannot be changed.');
        }
        $rootCause = trim($rootCause);
        $findings = trim($findings);
        if ($rootCause === '' || mb_strlen($rootCause) > 5_000 || mb_strlen($findings) > 10_000) {
            throw new \InvalidArgumentException('Record the root cause (and findings).');
        }
        $this->rootCause = $rootCause;
        $this->findings = $findings === '' ? null : $findings;
        $this->status = 'investigating';

        return $this;
    }

    public function close(User $by, int $openActions): static
    {
        if ($this->status !== 'investigating') {
            throw new \DomainException('Investigate the incident (root cause) before closing it.');
        }
        if ($openActions > 0) {
            throw new \DomainException('Finish every corrective action before closing the incident.');
        }
        $this->status = 'closed';
        $this->closedBy = $by;
        $this->closedAt = new \DateTimeImmutable();

        return $this;
    }
}
