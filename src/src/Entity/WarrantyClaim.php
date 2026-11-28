<?php

namespace App\Entity;

use App\Repository\WarrantyClaimRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A client's warranty claim after handover (WC-001…): what is wrong and where, who is responsible, and the decision
 * (accepted, rejected with a reason) and fix, with the cost of the remedy.
 */
#[ORM\Entity(repositoryClass: WarrantyClaimRepository::class)]
#[ORM\Table(name: 'warranty_claim')]
#[ORM\UniqueConstraint(name: 'uniq_warranty_claim_number', columns: ['project_id', 'number'])]
class WarrantyClaim
{
    public const STATUSES = ['open', 'accepted', 'rejected', 'fixed'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $reportedOn;

    #[ORM\Column(length: 180)]
    private string $reportedBy;

    #[ORM\Column(length: 180)]
    private string $location;

    #[ORM\Column(type: Types::TEXT)]
    private string $description;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(name: 'supplier_id', nullable: true, onDelete: 'RESTRICT')]
    private ?Supplier $responsible = null;

    #[ORM\Column(length: 12)]
    private string $status = 'open';

    #[ORM\Column(length: 2000, nullable: true)]
    private ?string $resolution = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $remedyCostMinor = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $fixedOn = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, int $number, \DateTimeImmutable $reportedOn, string $reportedBy, string $location, string $description, ?Supplier $responsible, User $recordedBy)
    {
        $reportedBy = trim($reportedBy);
        $location = trim($location);
        $description = trim($description);
        if ($reportedBy === '' || mb_strlen($reportedBy) > 180 || $location === '' || mb_strlen($location) > 180 || $description === '' || mb_strlen($description) > 10_000) {
            throw new \InvalidArgumentException('A warranty claim needs who reported it, where and what is wrong.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->reportedOn = $reportedOn;
        $this->reportedBy = $reportedBy;
        $this->location = $location;
        $this->description = $description;
        $this->responsible = $responsible;
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('WC-%03d', $this->number); }
    public function getReportedOn(): \DateTimeImmutable { return $this->reportedOn; }
    public function getReportedBy(): string { return $this->reportedBy; }
    public function getLocation(): string { return $this->location; }
    public function getDescription(): string { return $this->description; }
    public function getResponsible(): ?Supplier { return $this->responsible; }
    public function getStatus(): string { return $this->status; }
    public function getResolution(): ?string { return $this->resolution; }
    public function getRemedyCostMinor(): ?int { return $this->remedyCostMinor; }
    public function getFixedOn(): ?\DateTimeImmutable { return $this->fixedOn; }
    public function getRecordedBy(): User { return $this->recordedBy; }

    public function decide(string $decision, string $reason): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('Only an open claim can be accepted or rejected.');
        }
        if (!in_array($decision, ['accepted', 'rejected'], true)) {
            throw new \InvalidArgumentException('Decision must be accepted or rejected.');
        }
        $reason = trim($reason);
        if ($decision === 'rejected' && $reason === '') {
            throw new \InvalidArgumentException('Give the reason for rejecting the claim.');
        }
        $this->status = $decision;
        $this->resolution = $reason === '' ? null : mb_substr($reason, 0, 2_000);

        return $this;
    }

    public function fix(\DateTimeImmutable $fixedOn, string $resolution, int $remedyCostMinor): static
    {
        if ($this->status !== 'accepted') {
            throw new \DomainException('Accept the claim before recording the fix.');
        }
        $resolution = trim($resolution);
        if ($resolution === '' || mb_strlen($resolution) > 2_000 || $remedyCostMinor < 0) {
            throw new \InvalidArgumentException('Describe the fix and give its cost (zero when charged to the subcontractor).');
        }
        $this->status = 'fixed';
        $this->fixedOn = $fixedOn;
        $this->resolution = $resolution;
        $this->remedyCostMinor = $remedyCostMinor;

        return $this;
    }
}
