<?php

namespace App\Entity;

use App\Repository\PromotionRedemptionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One use of a promotion by an online order; released again when the order is cancelled. */
#[ORM\Entity(repositoryClass: PromotionRedemptionRepository::class)]
#[ORM\Table(name: 'promotion_redemption')]
#[ORM\UniqueConstraint(name: 'uniq_promotion_redemption', columns: ['promotion_id', 'order_id'])]
#[ORM\Index(columns: ['promotion_id', 'customer_id', 'released'], name: 'idx_promotion_redemption_customer')]
class PromotionRedemption
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Promotion::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Promotion $promotion;

    #[ORM\ManyToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OnlineOrder $order;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Customer $customer;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(options: ['default' => false])]
    private bool $released = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Promotion $promotion, OnlineOrder $order, ?Customer $customer, int $amountMinor)
    {
        [$this->promotion, $this->order, $this->customer, $this->amountMinor] = [$promotion, $order, $customer, $amountMinor];
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getPromotion(): Promotion { return $this->promotion; }
    public function getOrder(): OnlineOrder { return $this->order; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function isReleased(): bool { return $this->released; }

    public function release(): void
    {
        if (!$this->released) {
            $this->released = true;
            $this->promotion->release();
        }
    }
}
