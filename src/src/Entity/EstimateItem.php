<?php

namespace App\Entity;

use App\Repository\EstimateItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A bill-of-quantities item: quantity (thousandths of the unit) at a unit rate that is either entered by hand or
 * built up from cost resources (rate snapshot, quantity per unit, wastage). The cost-code label names the cost code
 * the item's cost goes to when the estimate becomes a contract.
 */
#[ORM\Entity(repositoryClass: EstimateItemRepository::class)]
#[ORM\Table(name: 'estimate_item')]
#[ORM\UniqueConstraint(name: 'uniq_estimate_item_code', columns: ['section_id', 'code'])]
class EstimateItem
{
    public const MAX_QUANTITY_MILLI = 100_000_000;
    public const MAX_RATE_MINOR = 10_000_000_000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: EstimateSection::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private EstimateSection $section;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $description;

    #[ORM\Column(length: 16)]
    private string $unit;

    #[ORM\Column(type: Types::BIGINT)]
    private int $quantityMilli;

    /** Hand-entered unit rate; null when the rate is built up from resources. */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $manualRateMinor = null;

    /** @var list<array{resource_id: int|null, code: string, name: string, kind: string, unit: string, unit_price_minor: int, wastage_bp: int, quantity_per_unit_milli: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $buildUp = [];

    #[ORM\Column(length: 32)]
    private string $costCodeLabel;

    #[ORM\Column]
    private int $position;

    public function __construct(EstimateSection $section, string $code, string $description, string $unit, int $quantityMilli, string $costCodeLabel, int $position)
    {
        $this->section = $section;
        $this->position = $position;
        $this->describe($code, $description, $unit, $quantityMilli, $costCodeLabel);
    }

    public function getId(): ?int { return $this->id; }
    public function getSection(): EstimateSection { return $this->section; }
    public function getCode(): string { return $this->code; }
    public function getDescription(): string { return $this->description; }
    public function getUnit(): string { return $this->unit; }
    public function getQuantityMilli(): int { return $this->quantityMilli; }
    public function getManualRateMinor(): ?int { return $this->manualRateMinor; }
    /** @return list<array{resource_id: int|null, code: string, name: string, kind: string, unit: string, unit_price_minor: int, wastage_bp: int, quantity_per_unit_milli: int}> */
    public function getBuildUp(): array { return $this->buildUp; }
    public function getCostCodeLabel(): string { return $this->costCodeLabel; }
    public function getPosition(): int { return $this->position; }

    public function describe(string $code, string $description, string $unit, int $quantityMilli, string $costCodeLabel): static
    {
        $code = trim($code);
        $description = trim($description);
        $unit = trim($unit);
        $costCodeLabel = trim($costCodeLabel);
        if ($code === '' || mb_strlen($code) > 32 || $description === '' || mb_strlen($description) > 255 || $unit === '' || mb_strlen($unit) > 16 || $costCodeLabel === '' || mb_strlen($costCodeLabel) > 32) {
            throw new \InvalidArgumentException('An item needs a code, a description, a unit and a cost code (codes and units are short).');
        }
        if ($quantityMilli < 0 || $quantityMilli > self::MAX_QUANTITY_MILLI) {
            throw new \InvalidArgumentException('Quantity must be between 0 and 100000 with at most three decimals.');
        }
        $this->code = $code;
        $this->description = $description;
        $this->unit = $unit;
        $this->quantityMilli = $quantityMilli;
        $this->costCodeLabel = $costCodeLabel;

        return $this;
    }

    /**
     * Prices the item by hand ($manualRateMinor) or by a resource build-up (non-empty $buildUp).
     *
     * @param list<array{resource_id: int|null, code: string, name: string, kind: string, unit: string, unit_price_minor: int, wastage_bp: int, quantity_per_unit_milli: int}> $buildUp
     */
    public function price(?int $manualRateMinor, array $buildUp): static
    {
        if (($manualRateMinor === null) === ($buildUp === [])) {
            throw new \InvalidArgumentException('Price the item either with a unit rate or with a resource build-up.');
        }
        if ($manualRateMinor !== null && ($manualRateMinor < 0 || $manualRateMinor > self::MAX_RATE_MINOR)) {
            throw new \InvalidArgumentException('The unit rate must be between 0 and 100000000.00.');
        }
        if (count($buildUp) > 30) {
            throw new \InvalidArgumentException('Use at most 30 build-up lines per item.');
        }
        foreach ($buildUp as $line) {
            if ($line['quantity_per_unit_milli'] < 1 || $line['quantity_per_unit_milli'] > 1_000_000 || $line['unit_price_minor'] < 0 || $line['unit_price_minor'] > self::MAX_RATE_MINOR || $line['wastage_bp'] < 0 || $line['wastage_bp'] > 10_000) {
                throw new \InvalidArgumentException('Each build-up line needs a quantity per unit from 0.001 to 1000.');
            }
        }
        $this->manualRateMinor = $manualRateMinor;
        $this->buildUp = array_values($buildUp);

        return $this;
    }

    public function copyFor(EstimateSection $section): self
    {
        $copy = new self($section, $this->code, $this->description, $this->unit, $this->quantityMilli, $this->costCodeLabel, $this->position);
        $copy->manualRateMinor = $this->manualRateMinor;
        $copy->buildUp = $this->buildUp;

        return $copy;
    }
}
