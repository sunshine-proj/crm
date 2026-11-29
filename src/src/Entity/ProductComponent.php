<?php

namespace App\Entity;

use App\Repository\ProductComponentRepository;
use Doctrine\ORM\Mapping as ORM;

/** One component of a bundle or kit: selling the bundle reserves, dispatches and returns this product's stock. */
#[ORM\Entity(repositoryClass: ProductComponentRepository::class)]
#[ORM\Table(name: 'product_component')]
#[ORM\UniqueConstraint(name: 'uniq_product_component', columns: ['bundle_id', 'component_id'])]
class ProductComponent
{
    public const MAX_QUANTITY = 1000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Product $bundle;

    #[ORM\ManyToOne(targetEntity: Product::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Product $component;

    #[ORM\Column]
    private int $quantity;

    public function __construct(Product $bundle, Product $component, int $quantity)
    {
        if (!$bundle->isBundle()) {
            throw new \InvalidArgumentException('Only a bundle has components.');
        }
        if ($component->getKind() !== 'physical') {
            throw new \InvalidArgumentException(sprintf('%s is not a physical product; bundles hold physical products only.', $component->getSku()));
        }
        if ($quantity < 1 || $quantity > self::MAX_QUANTITY) {
            throw new \InvalidArgumentException(sprintf('A component quantity is a whole number from 1 to %d.', self::MAX_QUANTITY));
        }
        [$this->bundle, $this->component, $this->quantity] = [$bundle, $component, $quantity];
    }

    public function getId(): ?int { return $this->id; }
    public function getBundle(): Product { return $this->bundle; }
    public function getComponent(): Product { return $this->component; }
    public function getQuantity(): int { return $this->quantity; }
}
