<?php

namespace App\Entity;

use App\Repository\GiftCardTransactionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One change of a gift card's balance: issued (+), spent on an order (−), refunded back (+), expired (−) or
 * cancelled (−). The amounts of a card always add up to its balance.
 */
#[ORM\Entity(repositoryClass: GiftCardTransactionRepository::class)]
#[ORM\Table(name: 'gift_card_transaction')]
#[ORM\Index(columns: ['card_id'], name: 'idx_gift_card_transaction_card')]
class GiftCardTransaction
{
    public const TYPES = ['issue', 'redeem', 'refund', 'expire', 'void'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: GiftCard::class)]
    #[ORM\JoinColumn(name: 'card_id', nullable: false, onDelete: 'RESTRICT')]
    private GiftCard $card;

    #[ORM\Column(length: 10)]
    private string $type;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $balanceAfterMinor;

    #[ORM\ManyToOne(targetEntity: OrderPayment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?OrderPayment $payment = null;

    #[ORM\Column(length: 255)]
    private string $note;

    #[ORM\Column(length: 180)]
    private string $actor;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(GiftCard $card, string $type, int $amountMinor, ?OrderPayment $payment, string $note, string $actor)
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Unknown gift card transaction.');
        }
        if (($type === 'issue' || $type === 'refund') !== ($amountMinor > 0) || $amountMinor === 0) {
            throw new \InvalidArgumentException('Issues and refunds add to a card; everything else takes from it.');
        }
        [$this->card, $this->type, $this->amountMinor, $this->balanceAfterMinor, $this->payment, $this->note, $this->actor] = [$card, $type, $amountMinor, $card->getBalanceMinor(), $payment, mb_substr($note, 0, 255), $actor];
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCard(): GiftCard { return $this->card; }
    public function getType(): string { return $this->type; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getBalanceAfterMinor(): int { return $this->balanceAfterMinor; }
    public function getPayment(): ?OrderPayment { return $this->payment; }
    public function getNote(): string { return $this->note; }
    public function getActor(): string { return $this->actor; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
