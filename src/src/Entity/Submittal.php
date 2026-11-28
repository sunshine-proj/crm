<?php

namespace App\Entity;

use App\Repository\SubmittalRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Shop drawings, material samples, product data or method statements sent for approval (SUB-001…), in revisions:
 * reviewed as approved, approved as noted, revise and resubmit, or rejected; a resubmission raises the revision.
 */
#[ORM\Entity(repositoryClass: SubmittalRepository::class)]
#[ORM\Table(name: 'submittal')]
#[ORM\UniqueConstraint(name: 'uniq_submittal_number', columns: ['project_id', 'number'])]
class Submittal
{
    public const KINDS = ['shop_drawing', 'material_sample', 'product_data', 'method_statement'];
    public const REVIEWS = ['approved', 'approved_as_noted', 'revise_resubmit', 'rejected'];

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
    private string $kind;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Supplier $supplier;

    #[ORM\Column]
    private int $revision = 1;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $dueDate;

    #[ORM\Column(length: 20)]
    private string $status = 'submitted';

    #[ORM\Column(length: 2000, nullable: true)]
    private ?string $reviewComment = null;

    #[ORM\ManyToOne(targetEntity: SiteFile::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?SiteFile $file = null;

    /** @var list<array{revision: int, status: string, comment: string|null, reviewed_by: string, reviewed_at: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $history = [];

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    public function __construct(Project $project, int $number, string $title, string $kind, ?Supplier $supplier, \DateTimeImmutable $dueDate, User $createdBy)
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255 || !in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('A submittal needs a title and a kind: shop drawing, material sample, product data or method statement.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->title = $title;
        $this->kind = $kind;
        $this->supplier = $supplier;
        $this->dueDate = $dueDate;
        $this->createdBy = $createdBy;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getReference(): string { return sprintf('SUB-%03d', $this->number); }
    public function getTitle(): string { return $this->title; }
    public function getKind(): string { return $this->kind; }
    public function getSupplier(): ?Supplier { return $this->supplier; }
    public function getRevision(): int { return $this->revision; }
    public function getDueDate(): \DateTimeImmutable { return $this->dueDate; }
    public function getStatus(): string { return $this->status; }
    public function getReviewComment(): ?string { return $this->reviewComment; }
    public function getFile(): ?SiteFile { return $this->file; }
    /** @return list<array{revision: int, status: string, comment: string|null, reviewed_by: string, reviewed_at: string}> */
    public function getHistory(): array { return $this->history; }
    public function getCreatedBy(): User { return $this->createdBy; }

    public function attach(SiteFile $file): static
    {
        if ($file->getPurpose() !== 'submittal' || $file->getProject()->getId() !== $this->project->getId()) {
            throw new \InvalidArgumentException('The file is not a submittal file of this project.');
        }
        if ($this->status !== 'submitted') {
            throw new \DomainException('Files are attached to a submitted revision only.');
        }
        $this->file = $file;

        return $this;
    }

    public function review(string $status, string $comment, User $reviewer): static
    {
        if ($this->status !== 'submitted') {
            throw new \DomainException('Only a submitted revision can be reviewed.');
        }
        if (!in_array($status, self::REVIEWS, true)) {
            throw new \InvalidArgumentException('Review must be approved, approved_as_noted, revise_resubmit or rejected.');
        }
        $comment = trim($comment);
        if ($status !== 'approved' && $comment === '') {
            throw new \InvalidArgumentException('Give the review comments.');
        }
        $this->status = $status;
        $this->reviewComment = $comment === '' ? null : mb_substr($comment, 0, 2000);
        $this->history[] = ['revision' => $this->revision, 'status' => $status, 'comment' => $this->reviewComment, 'reviewed_by' => $reviewer->getUserIdentifier(), 'reviewed_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM)];

        return $this;
    }

    public function resubmit(\DateTimeImmutable $dueDate): static
    {
        if ($this->status !== 'revise_resubmit') {
            throw new \DomainException('Only a submittal returned for revision can be resubmitted.');
        }
        ++$this->revision;
        $this->status = 'submitted';
        $this->reviewComment = null;
        $this->file = null;
        $this->dueDate = $dueDate;

        return $this;
    }
}
