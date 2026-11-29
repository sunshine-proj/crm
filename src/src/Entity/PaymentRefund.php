<?php

namespace App\Entity;

use App\Repository\PaymentRefundRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Money given back on an order payment, through the provider (card) or by finance (transfer, cash). Above the
 * e-commerce refund limit it waits for a finance user other than the requester. It may belong to a credit note.
 */
#[ORM\Entity(repositoryClass: PaymentRefundRepository::class)]
#[ORM\Table(name: 'payment_refund')]
#[ORM\Index(columns: ['payment_id'], name: 'idx_payment_refund_payment')]
class PaymentRefund
{
    public const STATUSES = ['pending_approval', 'completed', 'failed', 'rejected'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: OrderPayment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private OrderPayment $payment;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 500)]
    private string $reason;

    #[ORM\Column(length: 20)]
    private string $status;

    #[ORM\Column(length: 180)]
    private string $requestedBy;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $decidedBy = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $providerReference = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $failureMessage = null;

    #[ORM\ManyToOne(targetEntity: CreditNote::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CreditNote $creditNote = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    public function __construct(OrderPayment $payment, int $amountMinor, string $reason, string $requestedBy, bool $needsApproval)
    {
        $reason = trim($reason);
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('A refund is for a positive amount.');
        }
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new \InvalidArgumentException('Give the reason for the refund in up to 500 characters.');
        }
        [$this->payment, $this->amountMinor, $this->reason, $this->requestedBy, $this->status] = [$payment, $amountMinor, $reason, $requestedBy, $needsApproval ? 'pending_approval' : 'completed'];
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getPayment(): OrderPayment { return $this->payment; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getReason(): string { return $this->reason; }
    public function getStatus(): string { return $this->status; }
    public function getRequestedBy(): string { return $this->requestedBy; }
    public function getDecidedBy(): ?string { return $this->decidedBy; }
    public function getProviderReference(): ?string { return $this->providerReference; }
    public function getFailureMessage(): ?string { return $this->failureMessage; }
    public function getCreditNote(): ?CreditNote { return $this->creditNote; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getCompletedAt(): ?\DateTimeImmutable { return $this->completedAt; }

    public function approve(string $actor): static
    {
        if ($this->status !== 'pending_approval') {
            throw new \DomainException('Only a refund waiting for approval can be approved.');
        }
        if ($actor === $this->requestedBy) {
            throw new \DomainException('A refund is approved by someone other than the person who asked for it.');
        }
        [$this->status, $this->decidedBy] = ['completed', $actor];

        return $this;
    }

    public function reject(string $actor): static
    {
        if ($this->status !== 'pending_approval') {
            throw new \DomainException('Only a refund waiting for approval can be rejected.');
        }
        [$this->status, $this->decidedBy] = ['rejected', $actor];

        return $this;
    }

    public function completed(?string $providerReference, \DateTimeImmutable $at): static
    {
        [$this->providerReference, $this->completedAt] = [$providerReference, $at];

        return $this;
    }

    public function failed(string $message): static
    {
        [$this->status, $this->failureMessage] = ['failed', mb_substr($message, 0, 255)];

        return $this;
    }

    public function forCreditNote(?CreditNote $note): static
    {
        $this->creditNote = $note;

        return $this;
    }
}
