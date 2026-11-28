<?php

namespace App\Entity;

use App\Repository\BudgetTransferRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Moves budget between two cost codes of a project without changing the contract value. Requested, then approved or
 * rejected by a quantity surveyor other than the requester; only approved transfers count in the cost report.
 */
#[ORM\Entity(repositoryClass: BudgetTransferRepository::class)]
#[ORM\Table(name: 'budget_transfer')]
#[ORM\Index(columns: ['project_id', 'status'], name: 'idx_budget_transfer_project_status')]
class BudgetTransfer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\ManyToOne(targetEntity: CostCode::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private CostCode $fromCostCode;

    #[ORM\ManyToOne(targetEntity: CostCode::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private CostCode $toCostCode;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 255)]
    private string $reason;

    #[ORM\Column(length: 16)]
    private string $status = 'submitted';

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $requestedBy;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $decisionComment = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(CostCode $from, CostCode $to, int $amountMinor, string $reason, User $requestedBy)
    {
        if ($from->getProject()->getId() !== $to->getProject()->getId()) {
            throw new \InvalidArgumentException('Both cost codes must belong to the same project.');
        }
        if ($from === $to || ($from->getId() !== null && $from->getId() === $to->getId())) {
            throw new \InvalidArgumentException('Choose two different cost codes.');
        }
        $reason = trim($reason);
        if ($amountMinor < 1 || $reason === '' || mb_strlen($reason) > 255) {
            throw new \InvalidArgumentException('A budget transfer needs a positive amount and a reason of up to 255 characters.');
        }
        $this->project = $from->getProject();
        $this->fromCostCode = $from;
        $this->toCostCode = $to;
        $this->amountMinor = $amountMinor;
        $this->reason = $reason;
        $this->requestedBy = $requestedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getFromCostCode(): CostCode { return $this->fromCostCode; }
    public function getToCostCode(): CostCode { return $this->toCostCode; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getReason(): string { return $this->reason; }
    public function getStatus(): string { return $this->status; }
    public function getRequestedBy(): User { return $this->requestedBy; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
    public function getDecisionComment(): ?string { return $this->decisionComment; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function decide(string $decision, User $actor, ?string $comment): static
    {
        if ($this->status !== 'submitted') {
            throw new \DomainException('Only a submitted budget transfer can be decided.');
        }
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new \InvalidArgumentException('Decision must be approved or rejected.');
        }
        if ($actor->getId() === $this->requestedBy->getId()) {
            throw new \DomainException('The requester of a budget transfer cannot decide it.');
        }
        $comment = $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 500) : null;
        if ($decision === 'rejected' && $comment === null) {
            throw new \InvalidArgumentException('Give a reason for the rejection.');
        }
        $this->status = $decision;
        $this->decidedBy = $actor;
        $this->decidedAt = new \DateTimeImmutable();
        $this->decisionComment = $comment;

        return $this;
    }
}
