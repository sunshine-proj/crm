<?php

namespace App\Entity;

use App\Repository\RfiRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Request for information to the designer, engineer or client (RFI-001…). Open until the answer is recorded, then
 * closed by the team once it has been acted on; an unsatisfactory answer can reopen it. Overdue open RFIs remind
 * the person who raised them.
 */
#[ORM\Entity(repositoryClass: RfiRepository::class)]
#[ORM\Table(name: 'rfi')]
#[ORM\UniqueConstraint(name: 'uniq_rfi_number', columns: ['project_id', 'number'])]
#[ORM\Index(columns: ['project_id', 'status'], name: 'idx_rfi_project_status')]
class Rfi
{
    public const STATUSES = ['open', 'answered', 'closed'];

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
    private string $subject;

    #[ORM\Column(type: Types::TEXT)]
    private string $question;

    #[ORM\Column(length: 180)]
    private string $addressedTo;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueDate;

    #[ORM\ManyToOne(targetEntity: Drawing::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Drawing $drawing = null;

    #[ORM\Column(length: 16)]
    private string $status = 'open';

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $answer = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $answeredBy = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $answeredOn = null;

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

    public function __construct(Project $project, int $number, string $subject, string $question, string $addressedTo, \DateTimeImmutable $dueDate, User $raisedBy)
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('RFI numbers start at 1.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->raisedBy = $raisedBy;
        $this->createdAt = new \DateTimeImmutable();
        $this->ask($subject, $question, $addressedTo, $dueDate);
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('RFI-%03d', $this->number); }
    public function getSubject(): string { return $this->subject; }
    public function getQuestion(): string { return $this->question; }
    public function getAddressedTo(): string { return $this->addressedTo; }
    public function getDueDate(): \DateTimeImmutable { return $this->dueDate; }
    public function getStatus(): string { return $this->status; }
    public function getDrawing(): ?Drawing { return $this->drawing; }

    public function referTo(?Drawing $drawing): static
    {
        if ($drawing !== null && $drawing->getProject()->getId() !== $this->project->getId()) {
            throw new \InvalidArgumentException('The drawing belongs to another project.');
        }
        $this->drawing = $drawing;

        return $this;
    }
    public function getAnswer(): ?string { return $this->answer; }
    public function getAnsweredBy(): ?string { return $this->answeredBy; }
    public function getAnsweredOn(): ?\DateTimeImmutable { return $this->answeredOn; }
    public function getRaisedBy(): User { return $this->raisedBy; }
    public function getClosedBy(): ?User { return $this->closedBy; }
    public function getClosedAt(): ?\DateTimeImmutable { return $this->closedAt; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isOverdueOn(\DateTimeImmutable $day): bool { return $this->status === 'open' && $this->dueDate < $day->setTime(0, 0); }

    /** Edits the question while no answer is recorded. */
    public function ask(string $subject, string $question, string $addressedTo, \DateTimeImmutable $dueDate): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('Only an open RFI can be edited.');
        }
        $subject = trim($subject);
        $question = trim($question);
        $addressedTo = trim($addressedTo);
        if ($subject === '' || mb_strlen($subject) > 255 || $question === '' || mb_strlen($question) > 10_000 || $addressedTo === '' || mb_strlen($addressedTo) > 180) {
            throw new \InvalidArgumentException('An RFI needs a subject (up to 255 characters), a question and the person or firm it is addressed to.');
        }
        $this->subject = $subject;
        $this->question = $question;
        $this->addressedTo = $addressedTo;
        $this->dueDate = $dueDate;

        return $this;
    }

    public function recordAnswer(string $answer, string $answeredBy, \DateTimeImmutable $answeredOn): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('Only an open RFI can be answered.');
        }
        $answer = trim($answer);
        $answeredBy = trim($answeredBy);
        if ($answer === '' || mb_strlen($answer) > 10_000 || $answeredBy === '' || mb_strlen($answeredBy) > 180) {
            throw new \InvalidArgumentException('Record the answer and who gave it.');
        }
        $this->answer = $answer;
        $this->answeredBy = $answeredBy;
        $this->answeredOn = $answeredOn;
        $this->status = 'answered';

        return $this;
    }

    public function close(User $by): static
    {
        if ($this->status !== 'answered') {
            throw new \DomainException('Only an answered RFI can be closed.');
        }
        $this->status = 'closed';
        $this->closedBy = $by;
        $this->closedAt = new \DateTimeImmutable();

        return $this;
    }

    /** The answer did not resolve the question: ask again with a new due date. The previous answer is kept in the question. */
    public function reopen(\DateTimeImmutable $dueDate, string $reason): static
    {
        if ($this->status === 'open') {
            throw new \DomainException('The RFI is already open.');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2_000) {
            throw new \InvalidArgumentException('Say why the RFI is reopened.');
        }
        $this->question = mb_substr($this->question."\n\nPrevious answer from ".$this->answeredBy.' ('.$this->answeredOn?->format('Y-m-d')."):\n".$this->answer."\n\nReopened: ".$reason, 0, 20_000);
        $this->answer = null;
        $this->answeredBy = null;
        $this->answeredOn = null;
        $this->closedBy = null;
        $this->closedAt = null;
        $this->dueDate = $dueDate;
        $this->status = 'open';

        return $this;
    }
}
