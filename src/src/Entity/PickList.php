<?php

namespace App\Entity;

use App\Repository\PickListRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A batch of orders picked together in one warehouse: the products and quantities to take from the shelves (bundles
 * as their components), and what was picked. It closes once every order on it has been packed.
 */
#[ORM\Entity(repositoryClass: PickListRepository::class)]
#[ORM\Table(name: 'pick_list')]
class PickList
{
    public const STATUSES = ['open', 'picked', 'closed'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    /** @var list<int> sales order ids */
    #[ORM\Column(type: Types::JSON)]
    private array $orderIds;

    /** @var list<array{product_id: int, sku: string, name: string, quantity: int, picked: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $lines;

    #[ORM\Column(length: 12)]
    private string $status = 'open';

    #[ORM\Column(length: 180)]
    private string $createdBy;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $pickedBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /**
     * @param list<int> $orderIds
     * @param list<array{product_id: int, sku: string, name: string, quantity: int, picked: int}> $lines
     */
    public function __construct(Warehouse $warehouse, array $orderIds, array $lines, string $createdBy)
    {
        if ($orderIds === [] || count($orderIds) > 100) {
            throw new \InvalidArgumentException('A pick list holds 1 to 100 orders.');
        }
        [$this->warehouse, $this->orderIds, $this->lines, $this->createdBy] = [$warehouse, array_values($orderIds), $lines, $createdBy];
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getWarehouse(): Warehouse { return $this->warehouse; }
    /** @return list<int> */
    public function getOrderIds(): array { return $this->orderIds; }
    /** @return list<array{product_id: int, sku: string, name: string, quantity: int, picked: int}> */
    public function getLines(): array { return $this->lines; }
    public function getStatus(): string { return $this->status; }
    public function getCreatedBy(): string { return $this->createdBy; }
    public function getPickedBy(): ?string { return $this->pickedBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** @param array<int, int> $picked quantity picked per product id */
    public function picked(array $picked, string $actor): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('This pick list has been picked already.');
        }
        foreach ($this->lines as $index => $line) {
            $quantity = $picked[$line['product_id']] ?? $line['quantity'];
            if (!is_int($quantity) || $quantity < 0 || $quantity > $line['quantity']) {
                throw new \InvalidArgumentException(sprintf('%s: picked quantity is a whole number from 0 to %d.', $line['sku'], $line['quantity']));
            }
            $this->lines[$index]['picked'] = $quantity;
        }
        [$this->status, $this->pickedBy] = ['picked', $actor];

        return $this;
    }

    public function close(): void
    {
        $this->status = 'closed';
    }
}
