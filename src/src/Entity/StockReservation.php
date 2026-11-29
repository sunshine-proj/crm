<?php

namespace App\Entity;

use App\Repository\StockReservationRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Stock held in a warehouse for one product of an online order. Active reservations lower the sellable stock and
 * cannot be taken by any other stock movement; dispatching the order uses them up, cancelling the order releases them,
 * and an unpaid order's reservations expire after the e-commerce module's time limit.
 */
#[ORM\Entity(repositoryClass: StockReservationRepository::class)]
#[ORM\Table(name: 'stock_reservation')]
#[ORM\Index(columns: ['product_id', 'warehouse_id', 'status'], name: 'idx_stock_reservation_stock')]
#[ORM\Index(columns: ['order_id', 'status'], name: 'idx_stock_reservation_order')]
class StockReservation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private OnlineOrder $order;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Product $product;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    /** Quantity still held; it goes down as the order is dispatched. */
    #[ORM\Column]
    private int $quantity;

    #[ORM\Column(length: 16)]
    private string $status = 'active';

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(OnlineOrder $order, Product $product, Warehouse $warehouse, int $quantity)
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('Reserve a positive quantity.');
        }
        $this->order = $order;
        $this->product = $product;
        $this->warehouse = $warehouse;
        $this->quantity = $quantity;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getOrder(): OnlineOrder { return $this->order; }
    public function getProduct(): Product { return $this->product; }
    public function getWarehouse(): Warehouse { return $this->warehouse; }
    public function getQuantity(): int { return $this->quantity; }
    public function getStatus(): string { return $this->status; }
    public function isActive(): bool { return $this->status === 'active'; }

    /** @return int the quantity used */
    public function consume(int $quantity): int
    {
        if (!$this->isActive() || $quantity < 1) {
            return 0;
        }
        $used = min($quantity, $this->quantity);
        $this->quantity -= $used;
        if ($this->quantity === 0) {
            $this->status = 'fulfilled';
        }
        $this->updatedAt = new \DateTimeImmutable();

        return $used;
    }

    public function release(): void
    {
        if ($this->isActive()) {
            $this->status = 'released';
            $this->updatedAt = new \DateTimeImmutable();
        }
    }

    public function expire(): void
    {
        if ($this->isActive()) {
            $this->status = 'expired';
            $this->updatedAt = new \DateTimeImmutable();
        }
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
