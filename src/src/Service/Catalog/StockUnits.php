<?php

namespace App\Service\Catalog;

use App\Entity\Product;
use App\Entity\ProductComponent;
use App\Repository\ProductComponentRepository;
use App\Repository\ProductRepository;

/**
 * Turns sold lines into the stock they move: a physical product moves itself, a bundle moves its components (times
 * the bundle quantity), and a digital good moves nothing. Reservation, dispatch and customer returns all ask this, so
 * a bundle never has stock of its own.
 */
final class StockUnits
{
    /** @var array<int, list<ProductComponent>> */
    private array $components = [];

    public function __construct(
        private readonly ProductRepository $products,
        private readonly ProductComponentRepository $componentRepository,
    ) {
    }

    /**
     * Lines of sales documents and shipments carry the components a bundle had when it was sold (`components`), so a
     * later change of the bundle never changes what an old order dispatches or a return brings back.
     *
     * @param iterable<array{product_id: int, quantity: int, components?: list<array{product_id: int, quantity: int}>}> $lines
     * @return array<int, int> stock quantity per physical product id
     */
    public function expand(iterable $lines): array
    {
        $units = [];
        foreach ($lines as $line) {
            if (isset($line['components']) && is_array($line['components'])) {
                foreach ($line['components'] as $component) {
                    $units[$component['product_id']] = ($units[$component['product_id']] ?? 0) + $component['quantity'] * $line['quantity'];
                }
                continue;
            }
            $product = $this->products->find($line['product_id']);
            if ($product === null) {
                // A deleted product cannot move stock; keep the id so callers report it.
                $units[$line['product_id']] = ($units[$line['product_id']] ?? 0) + $line['quantity'];
                continue;
            }
            foreach ($this->unitsOf($product) as $productId => $perUnit) {
                $units[$productId] = ($units[$productId] ?? 0) + $perUnit * $line['quantity'];
            }
        }

        return $units;
    }

    /** @return array<int, int> stock moved by one unit of the product, per physical product id */
    public function unitsOf(Product $product): array
    {
        if ($product->isDigital()) {
            return [];
        }
        if (!$product->isBundle()) {
            return [(int) $product->getId() => 1];
        }
        $units = [];
        foreach ($this->componentsOf($product) as $component) {
            $units[(int) $component->getComponent()->getId()] = $component->getQuantity();
        }

        return $units;
    }

    /**
     * What a sales line of the product records: the bundle's components as sold, or nothing for other products.
     *
     * @return array{components?: list<array{product_id: int, sku: string, quantity: int}>}
     */
    public function snapshot(Product $product): array
    {
        if (!$product->isBundle()) {
            return [];
        }
        $components = array_map(static fn (ProductComponent $component): array => ['product_id' => (int) $component->getComponent()->getId(), 'sku' => $component->getComponent()->getSku(), 'quantity' => $component->getQuantity()], $this->componentsOf($product));
        if ($components === []) {
            throw new \InvalidArgumentException(sprintf('Bundle %s has no components yet, so it cannot be sold.', $product->getSku()));
        }

        return ['components' => $components];
    }

    /** @return list<ProductComponent> */
    public function componentsOf(Product $bundle): array
    {
        return $this->components[(int) $bundle->getId()] ??= $this->componentRepository->findBy(['bundle' => $bundle], ['id' => 'ASC']);
    }

    public function forget(): void
    {
        $this->components = [];
    }
}
