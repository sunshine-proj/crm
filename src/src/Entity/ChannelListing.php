<?php

namespace App\Entity;

use App\Repository\ChannelListingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A product offered on a sales channel: its price there (net, in the channel currency), whether it is published, and
 * the safety stock kept back from what the channel is told it can sell, so a channel that syncs late does not oversell.
 */
#[ORM\Entity(repositoryClass: ChannelListingRepository::class)]
#[ORM\Table(name: 'channel_listing')]
#[ORM\UniqueConstraint(name: 'uniq_channel_listing', columns: ['channel_id', 'product_id'])]
class ChannelListing
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SalesChannel $channel;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Product $product;

    #[ORM\Column(type: Types::BIGINT)]
    private int $priceMinor;

    #[ORM\Column(options: ['default' => false])]
    private bool $published = false;

    #[ORM\Column(options: ['default' => 0])]
    private int $safetyStock = 0;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public const MAX_SAFETY_STOCK = 1_000_000;

    public function __construct(SalesChannel $channel, Product $product, int $priceMinor, bool $published, int $safetyStock = 0)
    {
        $this->channel = $channel;
        $this->product = $product;
        $this->offer($priceMinor, $published, $safetyStock);
    }

    public function getId(): ?int { return $this->id; }
    public function getChannel(): SalesChannel { return $this->channel; }
    public function getProduct(): Product { return $this->product; }
    public function getPriceMinor(): int { return $this->priceMinor; }
    public function isPublished(): bool { return $this->published; }
    public function getSafetyStock(): int { return $this->safetyStock; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    public function offer(int $priceMinor, bool $published, int $safetyStock = 0): static
    {
        if ($safetyStock < 0 || $safetyStock > self::MAX_SAFETY_STOCK) {
            throw new \InvalidArgumentException(sprintf('Safety stock is a whole number from 0 to %d.', self::MAX_SAFETY_STOCK));
        }
        if ($priceMinor < 0) {
            throw new \InvalidArgumentException('A channel price cannot be negative.');
        }
        if ($published && !$this->product->isActive()) {
            throw new \InvalidArgumentException('An inactive product cannot be published.');
        }
        $this->priceMinor = $priceMinor;
        $this->published = $published;
        $this->safetyStock = $safetyStock;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
