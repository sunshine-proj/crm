<?php

namespace App\Entity;

use App\Repository\CostResourcePriceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Append-only price history of a cost resource. */
#[ORM\Entity(repositoryClass: CostResourcePriceRepository::class)]
#[ORM\Table(name: 'cost_resource_price')]
#[ORM\Index(columns: ['resource_id', 'price_date'], name: 'idx_cost_resource_price_date')]
class CostResourcePrice
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: CostResource::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CostResource $resource;

    #[ORM\Column(type: Types::BIGINT)]
    private int $unitPriceMinor;

    #[ORM\Column]
    private int $wastageBp;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $priceDate;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $recordedAt;

    public function __construct(CostResource $resource, User $recordedBy)
    {
        $this->resource = $resource;
        $this->unitPriceMinor = $resource->getUnitPriceMinor();
        $this->wastageBp = $resource->getWastageBp();
        $this->priceDate = $resource->getPriceDate();
        $this->recordedBy = $recordedBy;
        $this->recordedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getResource(): CostResource { return $this->resource; }
    public function getUnitPriceMinor(): int { return $this->unitPriceMinor; }
    public function getWastageBp(): int { return $this->wastageBp; }
    public function getPriceDate(): \DateTimeImmutable { return $this->priceDate; }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function getRecordedAt(): \DateTimeImmutable { return $this->recordedAt; }
}
