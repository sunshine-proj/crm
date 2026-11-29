<?php

namespace App\Entity;

use App\Repository\ProductRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A stock-keeping unit. For online selling it may be a variant of a catalog item (with its attribute values such as
 * size and colour), a bundle of other products (which moves their stock, not its own), or a digital good (no stock and
 * no shipping), and it carries the data shipping and customs need.
 */
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\Table(name: 'product')]
#[ORM\UniqueConstraint(name: 'UNIQ_PRODUCT_SKU', columns: ['sku'])]
#[ORM\UniqueConstraint(name: 'uniq_product_barcode', columns: ['barcode'])]
class Product
{
    /** gift_card: a multi-purpose voucher sold at its face value (no stock, no shipping, no VAT when sold). */
    public const KINDS = ['physical', 'digital', 'bundle', 'gift_card'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $sku;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::BIGINT)]
    private int $unitPriceMinor;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column(length: 16, options: ['default' => 'physical'])]
    private string $kind = 'physical';

    /** GTIN-8, -12, -13 or -14 (EAN/UPC), check digit verified. */
    #[ORM\Column(length: 14, nullable: true)]
    private ?string $barcode = null;

    #[ORM\ManyToOne(targetEntity: CatalogItem::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CatalogItem $catalogItem = null;

    /** @var array<string, string> variant attribute values, by the catalog item's attribute names */
    #[ORM\Column(type: Types::JSON, options: ['default' => '{}'])]
    private array $attributes = [];

    #[ORM\Column(nullable: true)]
    private ?int $weightGrams = null;

    #[ORM\Column(nullable: true)]
    private ?int $lengthMm = null;

    #[ORM\Column(nullable: true)]
    private ?int $widthMm = null;

    #[ORM\Column(nullable: true)]
    private ?int $heightMm = null;

    #[ORM\Column(length: 10, nullable: true)]
    private ?string $hsCode = null;

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $originCountry = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $sku, string $name, string $currency, int $unitPriceMinor)
    {
        $this->sku = $sku;
        $this->name = $name;
        $this->currency = $currency;
        $this->unitPriceMinor = $unitPriceMinor;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getSku(): string { return $this->sku; }
    public function getName(): string { return $this->name; }
    public function getDescription(): ?string { return $this->description; }
    public function getCurrency(): string { return $this->currency; }
    public function getUnitPriceMinor(): int { return $this->unitPriceMinor; }
    public function isActive(): bool { return $this->active; }
    public function getKind(): string { return $this->kind; }
    public function isBundle(): bool { return $this->kind === 'bundle'; }
    /** Holds no stock and ships nothing: digital goods and gift cards. */
    public function isDigital(): bool { return $this->kind === 'digital' || $this->kind === 'gift_card'; }
    public function isGiftCard(): bool { return $this->kind === 'gift_card'; }
    public function getBarcode(): ?string { return $this->barcode; }
    public function getCatalogItem(): ?CatalogItem { return $this->catalogItem; }
    /** @return array<string, string> */
    public function getAttributes(): array { return $this->attributes; }
    public function getWeightGrams(): ?int { return $this->weightGrams; }
    /** @return array{length: ?int, width: ?int, height: ?int} millimetres */
    public function getDimensions(): array { return ['length' => $this->lengthMm, 'width' => $this->widthMm, 'height' => $this->heightMm]; }
    public function getHsCode(): ?string { return $this->hsCode; }
    public function getOriginCountry(): ?string { return $this->originCountry; }

    /**
     * Catalog data. Changing the kind is the caller's decision to guard (see CatalogService); the attribute values
     * must name exactly the catalog item's attributes.
     *
     * @param array<string, string> $attributes
     * @param array{length: ?int, width: ?int, height: ?int} $dimensions
     */
    public function describe(string $kind, ?string $barcode, ?CatalogItem $item, array $attributes, ?int $weightGrams, array $dimensions, ?string $hsCode, ?string $originCountry): static
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Kind must be one of '.implode(', ', self::KINDS).'.');
        }
        $barcode = $barcode === null || trim($barcode) === '' ? null : trim($barcode);
        if ($barcode !== null && !self::isValidGtin($barcode)) {
            throw new \InvalidArgumentException(sprintf('Barcode %s is not a valid GTIN (8, 12, 13 or 14 digits with a correct check digit).', $barcode));
        }
        $clean = [];
        foreach ($attributes as $name => $value) {
            $value = is_string($value) ? trim($value) : '';
            if ($value === '' || mb_strlen($value) > 40) {
                throw new \InvalidArgumentException(sprintf('Give the %s in up to 40 characters.', $name));
            }
            $clean[(string) $name] = $value;
        }
        $expected = $item?->getAttributeNames() ?? [];
        $given = array_keys($clean);
        sort($given);
        $sortedExpected = $expected;
        sort($sortedExpected);
        if ($given !== $sortedExpected) {
            throw new \InvalidArgumentException($expected === [] ? 'Only variants of a catalog item with attributes carry attribute values.' : 'Give a value for each attribute: '.implode(', ', $expected).'.');
        }
        foreach (['weight' => $weightGrams, 'length' => $dimensions['length'] ?? null, 'width' => $dimensions['width'] ?? null, 'height' => $dimensions['height'] ?? null] as $label => $measure) {
            if ($measure !== null && ($measure < 1 || $measure > 10_000_000)) {
                throw new \InvalidArgumentException(sprintf('The %s must be a positive whole number (grams or millimetres).', $label));
            }
        }
        if (($kind === 'digital' || $kind === 'gift_card') && ($weightGrams !== null || array_filter($dimensions) !== [])) {
            throw new \InvalidArgumentException('A digital good or gift card has no weight or dimensions.');
        }
        $hsCode = $hsCode === null || trim($hsCode) === '' ? null : preg_replace('/[\s.]/', '', $hsCode);
        if ($hsCode !== null && preg_match('/^\d{6,10}$/D', $hsCode) !== 1) {
            throw new \InvalidArgumentException('The HS code has 6 to 10 digits.');
        }
        $originCountry = $originCountry === null || trim($originCountry) === '' ? null : strtoupper(trim($originCountry));
        if ($originCountry !== null && preg_match('/^[A-Z]{2}$/D', $originCountry) !== 1) {
            throw new \InvalidArgumentException('The country of origin is a two-letter ISO code.');
        }
        ksort($clean);
        [$this->kind, $this->barcode, $this->catalogItem, $this->attributes, $this->weightGrams, $this->hsCode, $this->originCountry] = [$kind, $barcode, $item, $clean, $weightGrams, $hsCode, $originCountry];
        [$this->lengthMm, $this->widthMm, $this->heightMm] = [$dimensions['length'] ?? null, $dimensions['width'] ?? null, $dimensions['height'] ?? null];
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public static function isValidGtin(string $code): bool
    {
        if (preg_match('/^(\d{8}|\d{12,14})$/D', $code) !== 1) {
            return false;
        }
        $digits = array_map('intval', str_split($code));
        $check = array_pop($digits);
        $sum = 0;
        foreach (array_reverse($digits) as $index => $digit) {
            $sum += $digit * ($index % 2 === 0 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10 === $check;
    }

    public function update(string $sku, string $name, ?string $description, string $currency, int $unitPriceMinor, bool $active): static
    {
        $this->sku = $sku;
        $this->name = $name;
        $this->description = $description;
        $this->currency = $currency;
        $this->unitPriceMinor = $unitPriceMinor;
        $this->active = $active;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}