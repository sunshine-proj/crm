<?php

namespace App\Entity;

use App\Repository\AuthorityApprovalRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A building permit, an authority inspection or another approval a project needs: who decides, the reference, the
 * date a decision or inspection is due, and the outcome. Pending items remind the person who recorded them.
 */
#[ORM\Entity(repositoryClass: AuthorityApprovalRepository::class)]
#[ORM\Table(name: 'authority_approval')]
#[ORM\Index(columns: ['project_id', 'status'], name: 'idx_authority_approval_project')]
class AuthorityApproval
{
    public const KINDS = ['building_permit', 'inspection', 'other'];
    public const OUTCOMES = ['granted', 'refused', 'passed', 'failed', 'withdrawn'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 180)]
    private string $authority;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $reference;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueDate;

    #[ORM\Column(length: 12)]
    private string $status = 'pending';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedOn = null;

    #[ORM\Column(length: 1000, nullable: true)]
    private ?string $note = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    public function __construct(Project $project, string $kind, string $title, string $authority, ?string $reference, \DateTimeImmutable $dueDate, User $createdBy)
    {
        $title = trim($title);
        $authority = trim($authority);
        $reference = $reference !== null && trim($reference) !== '' ? trim($reference) : null;
        if (!in_array($kind, self::KINDS, true) || $title === '' || mb_strlen($title) > 255 || $authority === '' || mb_strlen($authority) > 180 || ($reference !== null && mb_strlen($reference) > 80)) {
            throw new \InvalidArgumentException('Record the kind, what is applied for or inspected, and the authority.');
        }
        $this->project = $project;
        $this->kind = $kind;
        $this->title = $title;
        $this->authority = $authority;
        $this->reference = $reference;
        $this->dueDate = $dueDate;
        $this->createdBy = $createdBy;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getKind(): string { return $this->kind; }
    public function getTitle(): string { return $this->title; }
    public function getAuthority(): string { return $this->authority; }
    public function getReference(): ?string { return $this->reference; }
    public function getDueDate(): \DateTimeImmutable { return $this->dueDate; }
    public function getStatus(): string { return $this->status; }
    public function getDecidedOn(): ?\DateTimeImmutable { return $this->decidedOn; }
    public function getNote(): ?string { return $this->note; }
    public function getCreatedBy(): User { return $this->createdBy; }

    public function decide(string $outcome, \DateTimeImmutable $on, string $note): static
    {
        if ($this->status !== 'pending') {
            throw new \DomainException('The outcome is already recorded.');
        }
        $allowed = $this->kind === 'inspection' ? ['passed', 'failed', 'withdrawn'] : ['granted', 'refused', 'withdrawn'];
        if (!in_array($outcome, $allowed, true)) {
            throw new \InvalidArgumentException('Outcome must be one of '.implode(', ', $allowed).'.');
        }
        $note = trim($note);
        if (in_array($outcome, ['refused', 'failed'], true) && $note === '') {
            throw new \InvalidArgumentException('Note the reasons given by the authority.');
        }
        $this->status = $outcome;
        $this->decidedOn = $on;
        $this->note = $note === '' ? null : mb_substr($note, 0, 1000);

        return $this;
    }
}
