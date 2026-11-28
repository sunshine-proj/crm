<?php

namespace App\Entity;

use App\Repository\CostResourceRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Cost database entry for estimating: a material, labour, equipment or subcontract rate per unit, with a wastage
 * allowance and the date the price was last confirmed. Price changes are kept in CostResourcePrice; estimates keep
 * their own snapshot of the rate when a build-up line is added, so later price changes never rewrite them.
 */
#[ORM\Entity(repositoryClass: CostResourceRepository::class)]
#[ORM\Table(name: 'cost_resource')]
#[ORM\UniqueConstraint(name: 'uniq_cost_resource_code', columns: ['code'])]
class CostResource
{
    public const KINDS = ['material', 'labour', 'equipment', 'subcontract'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(length: 16)]
    private string $unit;

    #[ORM\Column(type: Types::BIGINT)]
    private int $unitPriceMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column]
    private int $wastageBp = 0;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $priceDate;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Product $product = null;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Supplier $supplier = null;

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $code, string $name, string $kind, string $unit, int $unitPriceMinor, string $currency, int $wastageBp, \DateTimeImmutable $priceDate)
    {
        $this->code = '';
        $this->currency = $currency;
        $this->createdAt = new \DateTimeImmutable();
        $this->describe($code, $name, $kind, $unit);
        $this->reprice($unitPriceMinor, $wastageBp, $priceDate);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getKind(): string { return $this->kind; }
    public function getUnit(): string { return $this->unit; }
    public function getUnitPriceMinor(): int { return $this->unitPriceMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getWastageBp(): int { return $this->wastageBp; }
    public function getPriceDate(): \DateTimeImmutable { return $this->priceDate; }
    public function getProduct(): ?Product { return $this->product; }
    public function getSupplier(): ?Supplier { return $this->supplier; }
    public function isActive(): bool { return $this->active; }

    public function describe(string $code, string $name, string $kind, string $unit): static
    {
        $code = trim($code);
        $name = trim($name);
        $unit = trim($unit);
        if ($code === '' || mb_strlen($code) > 32 || $name === '' || mb_strlen($name) > 255 || $unit === '' || mb_strlen($unit) > 16) {
            throw new \InvalidArgumentException('A cost resource needs a code (up to 32 characters), a name and a unit (up to 16).');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Kind must be material, labour, equipment or subcontract.');
        }
        $this->code = $code;
        $this->name = $name;
        $this->kind = $kind;
        $this->unit = $unit;

        return $this;
    }

    public function reprice(int $unitPriceMinor, int $wastageBp, \DateTimeImmutable $priceDate): static
    {
        if ($unitPriceMinor < 0 || $unitPriceMinor > 10_000_000_000 || $wastageBp < 0 || $wastageBp > 10_000) {
            throw new \InvalidArgumentException('Unit price must be between 0 and 100000000.00, and wastage between 0% and 100%.');
        }
        $this->unitPriceMinor = $unitPriceMinor;
        $this->wastageBp = $wastageBp;
        $this->priceDate = $priceDate;

        return $this;
    }

    public function link(?Product $product, ?Supplier $supplier): static
    {
        $this->product = $product;
        $this->supplier = $supplier;

        return $this;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }
}
