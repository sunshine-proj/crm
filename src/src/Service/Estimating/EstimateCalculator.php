<?php

namespace App\Service\Estimating;

use App\Entity\Estimate;
use App\Entity\EstimateItem;
use App\Entity\EstimateSection;

/**
 * Prices a bill of quantities in integer minor units, with no floats and exact intermediate products:
 * - build-up line = round(round(unit price × quantity per unit) × (1 + wastage));
 * - unit rate = hand-entered rate, or the sum of the build-up lines;
 * - item cost = round(unit rate × quantity);
 * - section: overhead, contingency and risk on cost, profit on cost plus those three, each rounded half up;
 * - item price = item cost plus its share of the section markup, split by largest remainder so items add up to the
 *   section price exactly.
 */
final class EstimateCalculator
{
    /**
     * @param list<EstimateSection> $sections
     * @param array<int, list<EstimateItem>> $itemsBySection section id (or spl_object_id) => items
     * @return array{sections: list<array<string, mixed>>, cost: int, overhead: int, contingency: int, risk: int, profit: int, price: int}
     */
    public function price(Estimate $estimate, array $sections, array $itemsBySection): array
    {
        $result = ['sections' => [], 'cost' => 0, 'overhead' => 0, 'contingency' => 0, 'risk' => 0, 'profit' => 0, 'price' => 0];
        foreach ($sections as $section) {
            $items = $itemsBySection[$section->getId() ?? spl_object_id($section)] ?? [];
            $rows = [];
            $cost = 0;
            foreach ($items as $item) {
                $rate = $this->unitRate($item);
                $itemCost = $this->roundedMulDiv($rate, $item->getQuantityMilli(), 1000);
                $cost = $this->add($cost, $itemCost);
                $rows[] = ['item' => $item, 'unit_rate' => $rate, 'cost' => $itemCost];
            }
            $markups = $section->effectiveMarkups();
            $overhead = $this->share($cost, $markups['overhead']);
            $contingency = $this->share($cost, $markups['contingency']);
            $risk = $this->share($cost, $markups['risk']);
            $profit = $this->share($this->add($this->add($cost, $overhead), $this->add($contingency, $risk)), $markups['profit']);
            $markup = $this->add($this->add($overhead, $contingency), $this->add($risk, $profit));
            foreach ($this->allocate(array_column($rows, 'cost'), $markup) as $index => $share) {
                $rows[$index]['price'] = $rows[$index]['cost'] + $share;
            }
            $price = $this->add($cost, $markup);
            $result['sections'][] = ['section' => $section, 'items' => $rows, 'cost' => $cost, 'overhead' => $overhead, 'contingency' => $contingency, 'risk' => $risk, 'profit' => $profit, 'price' => $price, 'markups' => $markups];
            foreach (['cost' => $cost, 'overhead' => $overhead, 'contingency' => $contingency, 'risk' => $risk, 'profit' => $profit, 'price' => $price] as $key => $value) {
                $result[$key] = $this->add($result[$key], $value);
            }
        }

        return $result;
    }

    public function unitRate(EstimateItem $item): int
    {
        if ($item->getManualRateMinor() !== null) {
            return $item->getManualRateMinor();
        }
        $rate = 0;
        foreach ($item->getBuildUp() as $line) {
            $rate = $this->add($rate, $this->lineCost($line['unit_price_minor'], $line['quantity_per_unit_milli'], $line['wastage_bp']));
        }

        return $rate;
    }

    public function lineCost(int $unitPriceMinor, int $quantityPerUnitMilli, int $wastageBp): int
    {
        return $this->roundedMulDiv($this->roundedMulDiv($unitPriceMinor, $quantityPerUnitMilli, 1000), 10_000 + $wastageBp, 10_000);
    }

    public function share(int $amount, int $bp): int
    {
        return $this->roundedMulDiv($amount, $bp, 10_000);
    }

    /**
     * Splits $total over the weights in proportion, by largest remainder; ties go to the earlier weight. A zero total
     * weight gives everything to nobody (all zero) unless $total is zero too.
     *
     * @param list<int> $weights non-negative
     * @return list<int>
     */
    public function allocate(array $weights, int $total): array
    {
        $whole = array_sum($weights);
        if ($whole <= 0 || $total === 0) {
            return array_fill(0, count($weights), 0);
        }
        $shares = [];
        $remainders = [];
        foreach ($weights as $index => $weight) {
            [$quotient, $remainder] = $this->mulDiv($weight, $total, $whole);
            $shares[$index] = $quotient;
            $remainders[$index] = $remainder;
        }
        $left = $total - array_sum($shares);
        arsort($remainders, SORT_NUMERIC);
        // arsort keeps the original order for equal remainders on PHP 8, so ties go to the earlier weight.
        foreach (array_keys($remainders) as $index) {
            if ($left <= 0) {
                break;
            }
            ++$shares[$index];
            --$left;
        }

        return array_values($shares);
    }

    public function roundedMulDiv(int $a, int $b, int $c): int
    {
        [$quotient, $remainder] = $this->mulDiv($a, $b, $c);

        return $remainder * 2 >= $c ? $this->add($quotient, 1) : $quotient;
    }

    /**
     * Exact floor(a × b / c) and remainder for non-negative a, b and 0 < c < 2^61, without an intermediate a × b
     * (binary long multiplication modulo c). Throws when the quotient itself does not fit.
     *
     * @return array{0: int, 1: int}
     */
    public function mulDiv(int $a, int $b, int $c): array
    {
        if ($a < 0 || $b < 0 || $c < 1 || $c >= 1 << 61) {
            throw new \InvalidArgumentException('mulDiv needs non-negative factors and a positive divisor below 2^61.');
        }
        $aq = intdiv($a, $c);
        $ar = $a % $c;
        $q = 0;
        $r = 0;
        while ($b > 0) {
            if (($b & 1) === 1) {
                $q = $this->add($q, $aq);
                $r += $ar;
                if ($r >= $c) {
                    $r -= $c;
                    $q = $this->add($q, 1);
                }
            }
            $b >>= 1;
            if ($b > 0) {
                $aq = $this->add($aq, $aq);
                $ar *= 2;
                if ($ar >= $c) {
                    $ar -= $c;
                    $aq = $this->add($aq, 1);
                }
            }
        }

        return [$q, $r];
    }

    private function add(int $a, int $b): int
    {
        if ($a > PHP_INT_MAX - $b) {
            throw new \OverflowException('The estimate is too large to calculate.');
        }

        return $a + $b;
    }
}
