<?php

namespace App\Entity;

use App\Repository\ShipmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ShipmentRepository::class)]
#[ORM\Table(name: 'shipment')]
#[ORM\Index(columns: ['sales_order_id'], name: 'idx_shipment_order')]
class Shipment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesDocument::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SalesDocument $salesOrder;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $reference = null;

    /** @var list<array{product_id: int, description: string, quantity: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $items = [];

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $shippedAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Carrier code (see CarrierRegistry), tracking and parcel data; null for shipments recorded without a parcel. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $carrier = null;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $trackingNumber = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $trackingUrl = null;

    #[ORM\Column(nullable: true)]
    private ?int $weightGrams = null;

    /** @var array{length?: ?int, width?: ?int, height?: ?int}|null millimetres */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $dimensions = null;

    /** @param list<array{product_id: int, description: string, quantity: int}> $items */
    public function __construct(SalesDocument $salesOrder, array $items, \DateTimeImmutable $shippedAt, ?string $reference)
    {
        $this->salesOrder = $salesOrder;
        $this->items = $items;
        $this->shippedAt = $shippedAt;
        $this->reference = $reference;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getSalesOrder(): SalesDocument { return $this->salesOrder; }
    public function getItems(): array { return $this->items; }
    public function getShippedAt(): \DateTimeImmutable { return $this->shippedAt; }
    public function getReference(): ?string { return $this->reference; }
    public function getCarrier(): ?string { return $this->carrier; }
    public function getTrackingNumber(): ?string { return $this->trackingNumber; }
    public function getTrackingUrl(): ?string { return $this->trackingUrl; }
    public function getWeightGrams(): ?int { return $this->weightGrams; }
    /** @return array{length?: ?int, width?: ?int, height?: ?int} */
    public function getDimensions(): array { return $this->dimensions ?? []; }

    /** @param array{length?: ?int, width?: ?int, height?: ?int} $dimensions */
    public function ship(string $carrier, ?string $trackingNumber, ?string $trackingUrl, ?int $weightGrams, array $dimensions): static
    {
        $trackingNumber = $trackingNumber === null || trim($trackingNumber) === '' ? null : trim($trackingNumber);
        if ($trackingNumber !== null && preg_match('/^[A-Za-z0-9 ._-]{3,64}$/D', $trackingNumber) !== 1) {
            throw new \InvalidArgumentException('A tracking number has 3 to 64 letters, digits, spaces, dots, dashes or underscores.');
        }
        if ($trackingUrl !== null && ($trackingUrl === '' || !str_starts_with($trackingUrl, 'https://') || mb_strlen($trackingUrl) > 500)) {
            throw new \InvalidArgumentException('The tracking link is an https:// address.');
        }
        foreach (array_merge(['weight' => $weightGrams], $dimensions) as $measure) {
            if ($measure !== null && (!is_int($measure) || $measure < 1 || $measure > 10_000_000)) {
                throw new \InvalidArgumentException('Weight and dimensions are positive whole numbers (grams, millimetres).');
            }
        }
        [$this->carrier, $this->trackingNumber, $this->trackingUrl, $this->weightGrams, $this->dimensions] = [mb_substr($carrier, 0, 32), $trackingNumber, $trackingUrl, $weightGrams, $dimensions === [] ? null : $dimensions];

        return $this;
    }
}