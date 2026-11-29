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

    /** Reduced price while the sale runs (from and until are optional ends of the window). */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $salePriceMinor = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $saleFrom = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $saleUntil = null;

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
    public function getSalePriceMinor(): ?int { return $this->salePriceMinor; }
    public function getSaleFrom(): ?\DateTimeImmutable { return $this->saleFrom; }
    public function getSaleUntil(): ?\DateTimeImmutable { return $this->saleUntil; }

    public function isOnSaleAt(\DateTimeImmutable $moment): bool
    {
        return $this->salePriceMinor !== null && ($this->saleFrom === null || $this->saleFrom <= $moment) && ($this->saleUntil === null || $moment < $this->saleUntil);
    }

    /** The price charged at that moment: the sale price while the sale runs, otherwise the regular price. */
    public function priceAt(\DateTimeImmutable $moment): int
    {
        return $this->isOnSaleAt($moment) ? (int) $this->salePriceMinor : $this->priceMinor;
    }

    public function putOnSale(?int $salePriceMinor, ?\DateTimeImmutable $from, ?\DateTimeImmutable $until): static
    {
        if ($salePriceMinor === null) {
            [$this->salePriceMinor, $this->saleFrom, $this->saleUntil] = [null, null, null];

            return $this;
        }
        if ($salePriceMinor < 0 || $salePriceMinor >= $this->priceMinor) {
            throw new \InvalidArgumentException('A sale price is lower than the regular price and not negative.');
        }
        if ($from !== null && $until !== null && $until <= $from) {
            throw new \InvalidArgumentException('The sale ends after it starts.');
        }
        [$this->salePriceMinor, $this->saleFrom, $this->saleUntil] = [$salePriceMinor, $from, $until];
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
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
