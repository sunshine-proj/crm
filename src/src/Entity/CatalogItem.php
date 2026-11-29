<?php

namespace App\Entity;

use App\Repository\CatalogItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * What a shop shows as one product page: name, description, category, images and the attributes its variants differ
 * by (for example size and colour). Each variant is a Product with its own SKU, barcode, stock and price.
 */
#[ORM\Entity(repositoryClass: CatalogItemRepository::class)]
#[ORM\Table(name: 'catalog_item')]
#[ORM\UniqueConstraint(name: 'uniq_catalog_item_code', columns: ['code'])]
class CatalogItem
{
    public const MAX_ATTRIBUTES = 3;
    public const MAX_DESCRIPTION = 20000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $name;

    /** Description for the shop page, in Markdown; storefronts render it and must escape HTML. */
    #[ORM\Column(type: Types::TEXT)]
    private string $description = '';

    #[ORM\ManyToOne(targetEntity: CatalogCategory::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CatalogCategory $category = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $attributeNames = [];

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @param list<string> $attributeNames */
    public function __construct(string $code, string $name, array $attributeNames = [])
    {
        $this->define($code, $name, '', null, $attributeNames, true);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getDescription(): string { return $this->description; }
    public function getCategory(): ?CatalogCategory { return $this->category; }
    /** @return list<string> */
    public function getAttributeNames(): array { return $this->attributeNames; }
    public function isActive(): bool { return $this->active; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** @param list<mixed> $attributeNames */
    public function define(string $code, string $name, string $description, ?CatalogCategory $category, array $attributeNames, bool $active): static
    {
        [$code, $name, $description] = [strtolower(trim($code)), trim($name), trim($description)];
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('Catalog item code: up to 64 lower-case letters, digits or dashes (used in shop URLs).');
        }
        if ($name === '' || mb_strlen($name) > 255) {
            throw new \InvalidArgumentException('Name the catalog item in up to 255 characters.');
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new \InvalidArgumentException(sprintf('The description has at most %d characters.', self::MAX_DESCRIPTION));
        }
        $names = [];
        foreach ($attributeNames as $attribute) {
            $attribute = is_string($attribute) ? strtolower(trim($attribute)) : '';
            if (preg_match('/^[a-z][a-z0-9_]{0,23}$/D', $attribute) !== 1) {
                throw new \InvalidArgumentException('Attribute names are up to 24 lower-case letters, digits or underscores, starting with a letter (for example size, colour).');
            }
            if (in_array($attribute, $names, true)) {
                throw new \InvalidArgumentException(sprintf('Attribute %s is named twice.', $attribute));
            }
            $names[] = $attribute;
        }
        if (count($names) > self::MAX_ATTRIBUTES) {
            throw new \InvalidArgumentException(sprintf('Variants differ by at most %d attributes.', self::MAX_ATTRIBUTES));
        }
        [$this->code, $this->name, $this->description, $this->category, $this->attributeNames, $this->active] = [$code, $name, $description, $category, $names, $active];
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
