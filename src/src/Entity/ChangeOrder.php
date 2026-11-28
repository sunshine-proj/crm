<?php

namespace App\Entity;

use App\Repository\ChangeOrderRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A variation to the client contract: its price to the client (negative for omissions), its effect on the cost
 * budget per cost code and on time. Lifecycle draft → submitted → approved | rejected, or withdrawn before a decision.
 * Approval is a four-eyes step (the author cannot decide) and adds a contract item and the budget adjustments.
 */
#[ORM\Entity(repositoryClass: ChangeOrderRepository::class)]
#[ORM\Table(name: 'change_order')]
#[ORM\UniqueConstraint(name: 'uniq_change_order_number', columns: ['project_id', 'number'])]
#[ORM\Index(columns: ['project_id', 'status'], name: 'idx_change_order_project_status')]
class ChangeOrder
{
    public const ORIGINS = ['client_instruction', 'contractor_claim'];
    public const STATUSES = ['draft', 'submitted', 'approved', 'rejected', 'withdrawn'];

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

    #[ORM\Column(length: 24)]
    private string $origin;

    #[ORM\Column(length: 16)]
    private string $status = 'draft';

    #[ORM\Column(type: Types::BIGINT)]
    private int $revenueMinor;

    /** @var list<array{cost_code_id: int, amount_minor: int}> budget adjustment per cost code */
    #[ORM\Column(type: Types::JSON)]
    private array $costLines;

    #[ORM\Column(options: ['default' => 0])]
    private int $timeImpactDays;

    /** @var list<array{description: string, unit: string, quantity_milli: int, rate_minor: int, amount_minor: int}> priced like bill items; their sum is the price change */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $pricedLines = [];

    /** The client's signed copy (a site file). */
    #[ORM\ManyToOne(targetEntity: SiteFile::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?SiteFile $signedCopy = null;

    /** The document-management record created for approval routing. */
    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Document $document = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $clientReference;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $author;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $decisionComment = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param list<array{cost_code_id: int, amount_minor: int}> $costLines */
    public function __construct(Project $project, int $number, User $author, string $title, string $description, string $origin, int $revenueMinor, array $costLines, int $timeImpactDays, ?string $clientReference)
    {
        if ($number < 1) {
            throw new \InvalidArgumentException('Change order numbers start at 1.');
        }
        $this->project = $project;
        $this->number = $number;
        $this->author = $author;
        $this->createdAt = new \DateTimeImmutable();
        $this->describe($title, $description, $origin, $revenueMinor, $costLines, $timeImpactDays, $clientReference);
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('CO-%03d', $this->number); }
    public function getTitle(): string { return $this->title; }
    public function getDescription(): string { return $this->description; }
    public function getOrigin(): string { return $this->origin; }
    public function getStatus(): string { return $this->status; }
    public function getRevenueMinor(): int { return $this->revenueMinor; }
    /** @return list<array{cost_code_id: int, amount_minor: int}> */
    public function getCostLines(): array { return $this->costLines; }
    public function getCostTotalMinor(): int { return array_sum(array_column($this->costLines, 'amount_minor')); }
    public function getTimeImpactDays(): int { return $this->timeImpactDays; }
    /** @return list<array{description: string, unit: string, quantity_milli: int, rate_minor: int, amount_minor: int}> */
    public function getPricedLines(): array { return $this->pricedLines; }
    public function getSignedCopy(): ?SiteFile { return $this->signedCopy; }
    public function getDocument(): ?Document { return $this->document; }

    /** @param list<array{description: string, unit: string, quantity_milli: int, rate_minor: int, amount_minor: int}> $lines */
    public function priceWith(array $lines): static
    {
        if ($this->status !== 'draft') {
            throw new \DomainException('Only a draft change order can be priced.');
        }
        if (count($lines) > 100) {
            throw new \InvalidArgumentException('Use at most 100 priced lines.');
        }
        $this->pricedLines = $lines;
        if ($lines !== []) {
            $this->revenueMinor = array_sum(array_column($lines, 'amount_minor'));
        }

        return $this;
    }

    public function attachSignedCopy(SiteFile $file): static
    {
        if ($this->status !== 'approved') {
            throw new \DomainException('Attach the client\'s signed copy to an approved change order.');
        }
        if ($file->getProject()->getId() !== $this->project->getId()) {
            throw new \InvalidArgumentException('The file belongs to another project.');
        }
        $this->signedCopy = $file;

        return $this;
    }

    public function linkDocument(Document $document): static
    {
        if ($this->document !== null) {
            throw new \DomainException('The change order is already in document management.');
        }
        $this->document = $document;

        return $this;
    }
    public function getClientReference(): ?string { return $this->clientReference; }
    public function getAuthor(): User { return $this->author; }
    public function getSubmittedAt(): ?\DateTimeImmutable { return $this->submittedAt; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
    public function getDecisionComment(): ?string { return $this->decisionComment; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** @param list<array{cost_code_id: int, amount_minor: int}> $costLines */
    public function describe(string $title, string $description, string $origin, int $revenueMinor, array $costLines, int $timeImpactDays, ?string $clientReference): static
    {
        if ($this->status !== 'draft') {
            throw new \DomainException('Only a draft change order can be edited.');
        }
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255 || mb_strlen($description) > 10_000) {
            throw new \InvalidArgumentException('A change order needs a title of up to 255 characters and a description of up to 10000.');
        }
        if (!in_array($origin, self::ORIGINS, true)) {
            throw new \InvalidArgumentException('Origin must be client_instruction or contractor_claim.');
        }
        if ($timeImpactDays < -3650 || $timeImpactDays > 3650) {
            throw new \InvalidArgumentException('Time impact must be within ten years either way.');
        }
        if ($revenueMinor === 0 && $costLines === [] && $timeImpactDays === 0) {
            throw new \InvalidArgumentException('A change order must change the price, the cost budget or the time.');
        }
        $this->title = $title;
        $this->description = trim($description);
        $this->origin = $origin;
        $this->revenueMinor = $revenueMinor;
        $this->costLines = $costLines;
        $this->timeImpactDays = $timeImpactDays;
        $this->clientReference = $clientReference;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function submit(): static
    {
        $this->requireStatus('draft', 'Only a draft change order can be submitted.');
        $this->status = 'submitted';
        $this->submittedAt = new \DateTimeImmutable();
        $this->updatedAt = $this->submittedAt;

        return $this;
    }

    public function decide(string $decision, User $actor, ?string $comment): static
    {
        $this->requireStatus('submitted', 'Only a submitted change order can be decided.');
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new \InvalidArgumentException('Decision must be approved or rejected.');
        }
        if ($actor->getId() === $this->author->getId()) {
            throw new \DomainException('The author of a change order cannot decide it.');
        }
        if ($decision === 'rejected' && ($comment === null || trim($comment) === '')) {
            throw new \InvalidArgumentException('Give a reason for the rejection.');
        }
        $this->status = $decision;
        $this->decidedBy = $actor;
        $this->decidedAt = new \DateTimeImmutable();
        $this->decisionComment = $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 500) : null;
        $this->updatedAt = $this->decidedAt;

        return $this;
    }

    public function withdraw(): static
    {
        if (!in_array($this->status, ['draft', 'submitted'], true)) {
            throw new \DomainException('Only a draft or submitted change order can be withdrawn.');
        }
        $this->status = 'withdrawn';
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    private function requireStatus(string $status, string $message): void
    {
        if ($this->status !== $status) {
            throw new \DomainException($message);
        }
    }
}
