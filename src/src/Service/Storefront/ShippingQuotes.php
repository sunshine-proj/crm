<?php

namespace App\Service\Storefront;

use App\Entity\Product;
use App\Entity\SalesChannel;
use App\Repository\ShippingMethodRepository;
use App\Repository\ShippingRateRepository;
use App\Service\Catalog\StockUnits;
use App\Service\Module\ModuleGate;

/**
 * Shipping methods and prices offered at checkout. With the fulfilment module on, each active method of the channel
 * is offered at its cheapest rate that fits the destination, parcel weight and order value; methods without a fitting
 * rate are left out. Without the module (or without any method) there is one free standard method.
 */
final class ShippingQuotes
{
    public function __construct(
        private readonly ShippingMethodRepository $methods,
        private readonly ShippingRateRepository $rates,
        private readonly StockUnits $units,
        private readonly ModuleGate $modules,
    ) {
    }

    /** Whether shipping must be quoted from rates (and an order without a fitting method cannot check out). */
    public function ratesApply(SalesChannel $channel): bool
    {
        return $this->modules->isEnabled('fulfilment') && $this->methodsFor($channel) !== [];
    }

    /**
     * @param list<array{product: Product, quantity: int}> $lines
     * @return list<array{code: string, name: string, carrier: string, price_minor: int}>
     */
    public function quotes(SalesChannel $channel, ?string $country, array $lines, int $goodsMinor): array
    {
        if (!$this->ratesApply($channel)) {
            return [['code' => 'standard', 'name' => 'Standard delivery', 'carrier' => 'manual', 'price_minor' => 0]];
        }
        $weight = 0;
        foreach ($lines as $line) {
            $weight += $this->weightOf($line['product']) * $line['quantity'];
        }
        if ($weight === 0 && array_filter($lines, static fn (array $line): bool => !$line['product']->isDigital()) === []) {
            // Digital goods only: nothing is shipped.
            return [['code' => 'digital', 'name' => 'Digital delivery', 'carrier' => 'none', 'price_minor' => 0]];
        }
        $quotes = [];
        foreach ($this->methodsFor($channel) as $method) {
            $best = null;
            foreach ($this->rates->findBy(['method' => $method]) as $rate) {
                if ($rate->fits($country, $weight, $goodsMinor, $channel->getCurrency()) && ($best === null || $rate->getPriceMinor() < $best)) {
                    $best = $rate->getPriceMinor();
                }
            }
            if ($best !== null) {
                $quotes[] = ['code' => $method->getCode(), 'name' => $method->getName(), 'carrier' => $method->getCarrier(), 'price_minor' => $best];
            }
        }

        return $quotes;
    }

    /** Weight of one unit: the product's own, or for a bundle without one the sum of its components. */
    public function weightOf(Product $product): int
    {
        if ($product->getWeightGrams() !== null || !$product->isBundle()) {
            return (int) $product->getWeightGrams();
        }
        $weight = 0;
        foreach ($this->units->componentsOf($product) as $component) {
            $weight += (int) $component->getComponent()->getWeightGrams() * $component->getQuantity();
        }

        return $weight;
    }

    /** @return list<\App\Entity\ShippingMethod> */
    private function methodsFor(SalesChannel $channel): array
    {
        return array_values(array_filter($this->methods->findBy(['active' => true], ['position' => 'ASC', 'id' => 'ASC']), static fn ($method): bool => $method->getChannel() === null || $method->getChannel()->getId() === $channel->getId()));
    }
}
