<?php

namespace App\Entity;

use App\Repository\PaymentDisputeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A chargeback opened by the card holder's bank, with its status until it is won or lost. */
#[ORM\Entity(repositoryClass: PaymentDisputeRepository::class)]
#[ORM\Table(name: 'payment_dispute')]
#[ORM\UniqueConstraint(name: 'uniq_payment_dispute_reference', columns: ['provider_reference'])]
class PaymentDispute
{
    public const STATUSES = ['needs_response', 'under_review', 'won', 'lost'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: OrderPayment::class)]
    #[ORM\JoinColumn(name: 'payment_id', nullable: false, onDelete: 'RESTRICT')]
    private OrderPayment $payment;

    #[ORM\Column(length: 120)]
    private string $providerReference;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 80)]
    private string $reason;

    #[ORM\Column(length: 16)]
    private string $status = 'needs_response';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $respondBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(OrderPayment $payment, string $providerReference, int $amountMinor, string $reason, ?\DateTimeImmutable $respondBy)
    {
        [$this->payment, $this->providerReference, $this->amountMinor, $this->reason, $this->respondBy] = [$payment, $providerReference, $amountMinor, mb_substr($reason === '' ? 'unspecified' : $reason, 0, 80), $respondBy];
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getPayment(): OrderPayment { return $this->payment; }
    public function getProviderReference(): string { return $this->providerReference; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getReason(): string { return $this->reason; }
    public function getStatus(): string { return $this->status; }
    public function getRespondBy(): ?\DateTimeImmutable { return $this->respondBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isClosed(): bool { return in_array($this->status, ['won', 'lost'], true); }

    public function update(string $status): static
    {
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'under_review';
        }
        [$this->status, $this->updatedAt] = [$status, new \DateTimeImmutable()];

        return $this;
    }
}
