<?php

namespace App\Entity;

use App\Repository\GiftCardRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A multi-purpose gift card: money the organisation owes its holder until it is spent (a liability, not revenue).
 * Sold in an online order of its own (origin `order`) or by finance over the counter (origin `manual`), redeemed as an
 * order payment, credited again when such a payment is refunded, written off when it expires (breakage) and voided by
 * finance when its money goes back. Only a keyed hash of the code is stored; the code is shown once.
 *
 * The balance never exceeds the value: initial = balance + spent net of refunds + expired + voided.
 */
#[ORM\Entity(repositoryClass: GiftCardRepository::class)]
#[ORM\Table(name: 'gift_card')]
#[ORM\UniqueConstraint(name: 'uniq_gift_card_code', columns: ['code_hash'])]
#[ORM\Index(columns: ['order_id'], name: 'idx_gift_card_order')]
#[ORM\Index(columns: ['status', 'expires_on'], name: 'idx_gift_card_expiry')]
class GiftCard
{
    public const ORIGINS = ['order', 'manual'];
    public const STATUSES = ['active', 'disabled', 'expired', 'voided'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $codeHash;

    #[ORM\Column(length: 4)]
    private string $lastFour;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::BIGINT)]
    private int $initialMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $balanceMinor;

    #[ORM\Column(length: 20)]
    private string $status = 'active';

    #[ORM\Column(length: 10)]
    private string $origin;

    #[ORM\ManyToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?OnlineOrder $order = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $reference = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiresOn = null;

    #[ORM\Column(length: 180)]
    private string $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $codeHash, string $lastFour, string $currency, int $valueMinor, string $origin, ?OnlineOrder $order, ?string $reference, ?\DateTimeImmutable $expiresOn, string $createdBy)
    {
        if ($valueMinor < 1) {
            throw new \InvalidArgumentException('A gift card has a positive value.');
        }
        if (!in_array($origin, self::ORIGINS, true) || ($origin === 'order') !== ($order !== null)) {
            throw new \InvalidArgumentException('A gift card is sold in an order or issued by hand.');
        }
        if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new \InvalidArgumentException('The currency is a three-letter ISO code.');
        }
        $reference = $reference === null || trim($reference) === '' ? null : mb_substr(trim($reference), 0, 120);
        [$this->codeHash, $this->lastFour, $this->currency, $this->initialMinor, $this->balanceMinor, $this->origin, $this->order, $this->reference, $this->expiresOn, $this->createdBy]
            = [$codeHash, $lastFour, $currency, $valueMinor, $valueMinor, $origin, $order, $reference, $expiresOn?->setTime(0, 0), $createdBy];
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getCodeHash(): string { return $this->codeHash; }
    public function getLastFour(): string { return $this->lastFour; }
    public function getCurrency(): string { return $this->currency; }
    public function getInitialMinor(): int { return $this->initialMinor; }
    public function getBalanceMinor(): int { return $this->balanceMinor; }
    public function getStatus(): string { return $this->status; }
    public function getOrigin(): string { return $this->origin; }
    public function getOrder(): ?OnlineOrder { return $this->order; }
    public function getReference(): ?string { return $this->reference; }
    public function getExpiresOn(): ?\DateTimeImmutable { return $this->expiresOn; }
    public function getCreatedBy(): string { return $this->createdBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function isUnused(): bool { return $this->balanceMinor === $this->initialMinor; }

    public function isExpiredOn(\DateTimeImmutable $day): bool
    {
        return $this->expiresOn !== null && $this->expiresOn < $day->setTime(0, 0);
    }

    /** Why the card cannot pay now, or null when it can. */
    public function refusal(\DateTimeImmutable $now): ?string
    {
        return match (true) {
            $this->status === 'disabled' => 'This gift card is blocked.',
            $this->status === 'voided' => 'This gift card was cancelled.',
            $this->status === 'expired' || $this->isExpiredOn($now) => 'This gift card has expired.',
            $this->balanceMinor < 1 => 'This gift card has no balance left.',
            default => null,
        };
    }

    public function debit(int $amountMinor, \DateTimeImmutable $now): static
    {
        $refusal = $this->refusal($now);
        if ($refusal !== null) {
            throw new \DomainException($refusal);
        }
        if ($amountMinor < 1 || $amountMinor > $this->balanceMinor) {
            throw new \DomainException('The amount must be positive and within the card balance.');
        }
        $this->balanceMinor -= $amountMinor;

        return $this->touch();
    }

    /** Money of a refunded gift card payment comes back to the card (also when it has expired or is blocked since). */
    public function credit(int $amountMinor): static
    {
        if ($amountMinor < 1 || $this->balanceMinor + $amountMinor > $this->initialMinor) {
            throw new \DomainException('A gift card is credited at most what was spent from it.');
        }
        if ($this->status === 'voided') {
            throw new \DomainException('A cancelled gift card takes no money back.');
        }
        $this->balanceMinor += $amountMinor;
        if ($this->status === 'expired') {
            // What was spent before the expiry was never written off, so it comes back usable until the new date.
            $this->status = 'active';
            $this->expiresOn = null;
        }

        return $this->touch();
    }

    /** @return int the balance written off */
    public function expire(): int
    {
        if ($this->status !== 'active' && $this->status !== 'disabled') {
            throw new \DomainException('Only an active or blocked card expires.');
        }
        $written = $this->balanceMinor;
        [$this->balanceMinor, $this->status] = [0, 'expired'];
        $this->touch();

        return $written;
    }

    /** @return int the balance taken off the card */
    public function void(): int
    {
        if ($this->status === 'voided' || $this->status === 'expired') {
            throw new \DomainException(sprintf('A %s gift card cannot be cancelled.', $this->status));
        }
        $written = $this->balanceMinor;
        [$this->balanceMinor, $this->status] = [0, 'voided'];
        $this->touch();

        return $written;
    }

    public function block(bool $blocked): static
    {
        if (!in_array($this->status, ['active', 'disabled'], true)) {
            throw new \DomainException(sprintf('A %s gift card cannot be blocked or unblocked.', $this->status));
        }
        $this->status = $blocked ? 'disabled' : 'active';

        return $this->touch();
    }

    public function expireOn(?\DateTimeImmutable $day, \DateTimeImmutable $today): static
    {
        if (!in_array($this->status, ['active', 'disabled'], true)) {
            throw new \DomainException(sprintf('A %s gift card keeps its dates.', $this->status));
        }
        if ($day !== null && $day->setTime(0, 0) < $today->setTime(0, 0)) {
            throw new \InvalidArgumentException('The expiry date lies in the past.');
        }
        $this->expiresOn = $day?->setTime(0, 0);

        return $this->touch();
    }

    public function replaceCode(string $codeHash, string $lastFour): static
    {
        if (!in_array($this->status, ['active', 'disabled'], true)) {
            throw new \DomainException(sprintf('A %s gift card gets no new code.', $this->status));
        }
        [$this->codeHash, $this->lastFour] = [$codeHash, $lastFour];

        return $this->touch();
    }

    private function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
