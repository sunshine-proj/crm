<?php

namespace App\Entity;

use App\Repository\ChannelWarehouseRepository;
use Doctrine\ORM\Mapping as ORM;

/** A further warehouse a channel sells from, after its main warehouse, in priority order (lower first). */
#[ORM\Entity(repositoryClass: ChannelWarehouseRepository::class)]
#[ORM\Table(name: 'channel_warehouse')]
#[ORM\UniqueConstraint(name: 'uniq_channel_warehouse', columns: ['channel_id', 'warehouse_id'])]
class ChannelWarehouse
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SalesChannel $channel;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    #[ORM\Column]
    private int $priority;

    public function __construct(SalesChannel $channel, Warehouse $warehouse, int $priority)
    {
        if ($warehouse === $channel->getWarehouse()) {
            throw new \InvalidArgumentException('The main warehouse already comes first.');
        }
        [$this->channel, $this->warehouse, $this->priority] = [$channel, $warehouse, max(1, min(100, $priority))];
    }

    public function getId(): ?int { return $this->id; }
    public function getChannel(): SalesChannel { return $this->channel; }
    public function getWarehouse(): Warehouse { return $this->warehouse; }
    public function getPriority(): int { return $this->priority; }
}
