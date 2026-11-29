<?php

namespace App\Entity;

use App\Repository\CatalogCategoryRepository;
use Doctrine\ORM\Mapping as ORM;

/** A category of the online catalog, optionally inside another (at most three levels). */
#[ORM\Entity(repositoryClass: CatalogCategoryRepository::class)]
#[ORM\Table(name: 'catalog_category')]
#[ORM\UniqueConstraint(name: 'uniq_catalog_category_code', columns: ['code'])]
class CatalogCategory
{
    public const MAX_DEPTH = 3;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64)]
    private string $code;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?self $parent = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    public function __construct(string $code, string $name, ?self $parent = null, int $position = 0)
    {
        $this->define($code, $name, $parent, $position);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getParent(): ?self { return $this->parent; }
    public function getPosition(): int { return $this->position; }

    public function define(string $code, string $name, ?self $parent, int $position): static
    {
        [$code, $name] = [strtolower(trim($code)), trim($name)];
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('Category code: up to 64 lower-case letters, digits or dashes (used in shop URLs).');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Name the category in up to 120 characters.');
        }
        $depth = 1;
        for ($up = $parent; $up !== null; $up = $up->getParent()) {
            if ($up === $this) {
                throw new \InvalidArgumentException('A category cannot sit inside itself.');
            }
            ++$depth;
        }
        if ($depth > self::MAX_DEPTH) {
            throw new \InvalidArgumentException(sprintf('Categories nest at most %d levels deep.', self::MAX_DEPTH));
        }
        [$this->code, $this->name, $this->parent, $this->position] = [$code, $name, $parent, max(0, min(10000, $position))];

        return $this;
    }

    public function path(): string
    {
        return ($this->parent !== null ? $this->parent->path().' › ' : '').$this->name;
    }
}
