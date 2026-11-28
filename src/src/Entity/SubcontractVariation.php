<?php

namespace App\Entity;

use App\Repository\SubcontractVariationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A change to a subcontract's value (positive for extra work, negative for an omission). Proposed by a quantity
 * surveyor and approved by another; approval changes the subcontract value and so the committed cost.
 */
#[ORM\Entity(repositoryClass: SubcontractVariationRepository::class)]
#[ORM\Table(name: 'subcontract_variation')]
#[ORM\UniqueConstraint(name: 'uniq_subcontract_variation_number', columns: ['agreement_id', 'number'])]
class SubcontractVariation
{
    public const STATUSES = ['proposed', 'approved', 'rejected'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SubcontractAgreement::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private SubcontractAgreement $agreement;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(length: 500)]
    private string $description;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 16)]
    private string $status = 'proposed';

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $proposedBy;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $decisionComment = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(SubcontractAgreement $agreement, int $number, string $description, int $amountMinor, User $proposedBy)
    {
        $description = trim($description);
        if (!$agreement->isActive()) {
            throw new \DomainException('A closed subcontract cannot be varied.');
        }
        if ($description === '' || mb_strlen($description) > 500) {
            throw new \InvalidArgumentException('Describe the variation in up to 500 characters.');
        }
        if ($amountMinor === 0) {
            throw new \InvalidArgumentException('A variation changes the value; give a non-zero amount.');
        }
        $this->agreement = $agreement;
        $this->number = $number;
        $this->description = $description;
        $this->amountMinor = $amountMinor;
        $this->proposedBy = $proposedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAgreement(): SubcontractAgreement { return $this->agreement; }
    public function getNumber(): int { return $this->number; }
    public function getReference(): string { return sprintf('%s-V%02d', $this->agreement->getReference(), $this->number); }
    public function getDescription(): string { return $this->description; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getStatus(): string { return $this->status; }
    public function getProposedBy(): User { return $this->proposedBy; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
    public function getDecisionComment(): ?string { return $this->decisionComment; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** Records the decision; the caller applies an approval to the subcontract value in the same transaction. */
    public function decide(bool $approve, ?string $comment, User $actor): static
    {
        if ($this->status !== 'proposed') {
            throw new \DomainException('Only a proposed variation can be decided.');
        }
        if ($actor->getId() === $this->proposedBy->getId()) {
            throw new \DomainException('Someone other than the proposer decides the variation.');
        }
        $comment = $comment !== null ? trim($comment) : '';
        if (!$approve && $comment === '') {
            throw new \InvalidArgumentException('Give a reason for the rejection.');
        }
        $this->status = $approve ? 'approved' : 'rejected';
        $this->decidedBy = $actor;
        $this->decidedAt = new \DateTimeImmutable();
        $this->decisionComment = $comment === '' ? null : mb_substr($comment, 0, 500);

        return $this;
    }
}
