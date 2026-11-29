<?php

namespace App\Entity;

use App\Repository\OrderPaymentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A payment of an online order: by card through Stripe (a payment intent), by bank transfer or cash on delivery.
 * Card data never reaches the system. Captured money settles the order's invoice through an ordinary Payment
 * (`settledPayment`), refunds and disputes are tracked here, and provider fees come with the payout.
 */
#[ORM\Entity(repositoryClass: OrderPaymentRepository::class)]
#[ORM\Table(name: 'order_payment')]
#[ORM\UniqueConstraint(name: 'uniq_order_payment_reference', columns: ['provider', 'provider_reference'])]
#[ORM\Index(columns: ['order_id'], name: 'idx_order_payment_order')]
class OrderPayment
{
    /** external: paid outside the system (on the channel, or recorded by hand before payments were on); gift_card: spent from a GiftCard. */
    public const PROVIDERS = ['stripe', 'bank_transfer', 'cash_on_delivery', 'external', 'gift_card'];
    public const STATUSES = ['requires_payment', 'authorized', 'captured', 'failed', 'cancelled', 'refunded', 'disputed'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private OnlineOrder $order;

    #[ORM\Column(length: 20)]
    private string $provider;

    #[ORM\Column(length: 120)]
    private string $providerReference;

    #[ORM\Column(length: 20)]
    private string $status = 'requires_payment';

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $capturedMinor = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $refundedMinor = 0;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $feeMinor = 0;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $method = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $failureMessage = null;

    #[ORM\ManyToOne(targetEntity: Payment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Payment $settledPayment = null;

    #[ORM\ManyToOne(targetEntity: GiftCard::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?GiftCard $giftCard = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $capturedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(OnlineOrder $order, string $provider, string $providerReference, int $amountMinor)
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new \InvalidArgumentException('Unknown payment provider.');
        }
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('A payment is for a positive amount.');
        }
        [$this->order, $this->provider, $this->providerReference, $this->amountMinor, $this->currency] = [$order, $provider, mb_substr($providerReference, 0, 120), $amountMinor, $order->getCurrency()];
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getOrder(): OnlineOrder { return $this->order; }
    public function getProvider(): string { return $this->provider; }
    public function getProviderReference(): string { return $this->providerReference; }
    public function getStatus(): string { return $this->status; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getCapturedMinor(): int { return $this->capturedMinor; }
    public function getRefundedMinor(): int { return $this->refundedMinor; }
    public function getFeeMinor(): int { return $this->feeMinor; }
    public function getMethod(): ?string { return $this->method; }
    public function getFailureMessage(): ?string { return $this->failureMessage; }
    public function getSettledPayment(): ?Payment { return $this->settledPayment; }
    public function getCapturedAt(): ?\DateTimeImmutable { return $this->capturedAt; }
    public function getGiftCard(): ?GiftCard { return $this->giftCard; }

    public function fromGiftCard(GiftCard $card): static
    {
        if ($this->provider !== 'gift_card') {
            throw new \LogicException('Only a gift card payment names its card.');
        }
        $this->giftCard = $card;

        return $this;
    }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isOpen(): bool { return in_array($this->status, ['requires_payment', 'authorized'], true); }
    /** Captured money not refunded. */
    public function netMinor(): int { return $this->capturedMinor - $this->refundedMinor; }

    public function authorize(?string $method): static
    {
        if ($this->status === 'requires_payment') {
            $this->status = 'authorized';
            $this->method = $method ?? $this->method;
            $this->touch();
        }

        return $this;
    }

    /** @return bool whether this call captured it (false when it already was) */
    public function capture(int $amountMinor, ?string $method, \DateTimeImmutable $at): bool
    {
        if ($this->capturedMinor > 0) {
            return false;
        }
        if (!$this->isOpen() && $this->status !== 'failed') {
            throw new \DomainException(sprintf('A %s payment cannot be captured.', $this->status));
        }
        if ($amountMinor < 1 || $amountMinor > $this->amountMinor) {
            throw new \DomainException('The captured amount must be positive and not exceed the payment.');
        }
        [$this->status, $this->capturedMinor, $this->capturedAt, $this->failureMessage] = ['captured', $amountMinor, $at, null];
        $this->method = $method ?? $this->method;
        $this->touch();

        return true;
    }

    public function fail(string $message): static
    {
        if ($this->isOpen()) {
            [$this->status, $this->failureMessage] = ['failed', mb_substr($message, 0, 255)];
            $this->touch();
        }

        return $this;
    }

    public function cancel(): static
    {
        if ($this->isOpen() || $this->status === 'failed') {
            $this->status = 'cancelled';
            $this->touch();
        }

        return $this;
    }

    public function refund(int $amountMinor): static
    {
        if ($amountMinor < 1 || $amountMinor > $this->netMinor()) {
            throw new \DomainException(sprintf('At most %d.%02d can be refunded.', intdiv($this->netMinor(), 100), $this->netMinor() % 100));
        }
        $this->refundedMinor += $amountMinor;
        if ($this->refundedMinor === $this->capturedMinor) {
            $this->status = 'refunded';
        }
        $this->touch();

        return $this;
    }

    public function dispute(): static
    {
        if ($this->capturedMinor > 0) {
            $this->status = 'disputed';
            $this->touch();
        }

        return $this;
    }

    /** After a dispute is won the payment stands again; a lost one counts as refunded money. */
    public function closeDispute(bool $won, int $amountMinor): static
    {
        if ($this->status !== 'disputed') {
            return $this;
        }
        if ($won) {
            $this->status = 'captured';
        } else {
            $this->refundedMinor = min($this->capturedMinor, $this->refundedMinor + $amountMinor);
            $this->status = 'refunded';
        }
        $this->touch();

        return $this;
    }

    public function addFee(int $feeMinor): static
    {
        $this->feeMinor += $feeMinor;

        return $this;
    }

    public function settleWith(Payment $payment): static
    {
        $this->settledPayment = $payment;

        return $this;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
