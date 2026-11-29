<?php

namespace App\Service\Ecommerce;

/**
 * Totals of an online order in integer minor units, with one tax rate for the whole order (see TaxTreatment).
 *
 * Lines are given as charged: net, or tax-inclusive on channels whose prices include tax. An order discount is spread
 * over the goods lines in proportion to their amounts, and every rounding difference goes to the lines with the
 * largest remainders, so the shares always add up to the discount. The shipping charge is one more line at the same
 * rate. Tax is rounded per line or once for the order (per_rate_group, then shared out the same way), so net + tax =
 * gross on every line and on the order. Tax-inclusive orders keep the gross the customer was shown.
 */
final class OrderTotals
{
    /**
     * @param list<int> $charged amount charged per goods line (quantity × unit price)
     * @param array{treatment: string, code: ?string, rate_bp: int, rounding: ?string, note: string} $tax
     * @return array{
     *   basis: string, treatment: string, tax_code: ?string, rate_bp: int, rounding: ?string, note: string,
     *   lines: list<array{charged_minor: int, discount_minor: int, net_minor: int, tax_minor: int, gross_minor: int}>,
     *   shipping: array{charged_minor: int, net_minor: int, tax_minor: int, gross_minor: int},
     *   discount_minor: int, net_minor: int, tax_minor: int, gross_minor: int
     * }
     */
    public function calculate(array $charged, int $discountMinor, int $shippingMinor, bool $taxInclusive, array $tax): array
    {
        $goods = array_sum($charged);
        if ($discountMinor < 0 || $shippingMinor < 0 || in_array(true, array_map(static fn (int $amount): bool => $amount < 0, $charged), true)) {
            throw EcommerceRefused::invalid('Amounts, discounts and shipping charges cannot be negative.');
        }
        if ($discountMinor > $goods) {
            throw EcommerceRefused::invalid('The discount is larger than the goods total.');
        }
        $shares = self::share($discountMinor, $charged);
        $amounts = [];
        foreach ($charged as $index => $amount) {
            $amounts[] = $amount - $shares[$index];
        }
        $amounts[] = $shippingMinor;
        $rate = $tax['code'] === null ? 0 : $tax['rate_bp'];
        $perOrder = $tax['rounding'] === 'per_rate_group';

        if ($rate === 0) {
            $nets = $amounts;
            $taxes = array_fill(0, count($amounts), 0);
        } elseif ($taxInclusive) {
            if ($perOrder) {
                $gross = array_sum($amounts);
                $totalTax = $gross - self::netOfGross($gross, $rate);
                $taxes = self::share($totalTax, $amounts);
            } else {
                $taxes = array_map(static fn (int $amount): int => $amount - self::netOfGross($amount, $rate), $amounts);
            }
            $nets = array_map(static fn (int $amount, int $lineTax): int => $amount - $lineTax, $amounts, $taxes);
        } else {
            $nets = $amounts;
            $taxes = $perOrder ? self::share(self::taxOn(array_sum($amounts), $rate), $amounts) : array_map(static fn (int $amount): int => self::taxOn($amount, $rate), $amounts);
        }

        $lines = [];
        foreach ($charged as $index => $amount) {
            $lines[] = ['charged_minor' => $amount, 'discount_minor' => $shares[$index], 'net_minor' => $nets[$index], 'tax_minor' => $taxes[$index], 'gross_minor' => $nets[$index] + $taxes[$index]];
        }
        $last = count($amounts) - 1;
        $net = array_sum($nets);
        $taxTotal = array_sum($taxes);

        return [
            'basis' => $taxInclusive ? 'gross' : 'net', 'treatment' => $tax['treatment'], 'tax_code' => $tax['code'], 'rate_bp' => $rate, 'rounding' => $rate === 0 ? null : $tax['rounding'], 'note' => $tax['note'],
            'lines' => $lines,
            'shipping' => ['charged_minor' => $shippingMinor, 'net_minor' => $nets[$last], 'tax_minor' => $taxes[$last], 'gross_minor' => $nets[$last] + $taxes[$last]],
            'discount_minor' => $discountMinor, 'net_minor' => $net, 'tax_minor' => $taxTotal, 'gross_minor' => $net + $taxTotal,
        ];
    }

    /** gross × 10 000 ÷ (10 000 + rate), rounded half up. */
    public static function netOfGross(int $grossMinor, int $rateBp): int
    {
        return intdiv($grossMinor * 10000 * 2 + (10000 + $rateBp), (10000 + $rateBp) * 2);
    }

    /** net × rate ÷ 10 000, rounded half up. */
    public static function taxOn(int $netMinor, int $rateBp): int
    {
        return intdiv($netMinor * $rateBp + 5000, 10000);
    }

    /**
     * Splits $total over the weights in proportion (largest remainder method, ties to the earlier line); the parts
     * always add up to $total. With no weight at all, nothing is split.
     *
     * @param list<int> $weights
     * @return list<int>
     */
    public static function share(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum === 0 || $total === 0) {
            return array_fill(0, count($weights), 0);
        }
        if ($total > intdiv(PHP_INT_MAX, max(1, ...$weights))) {
            throw new \OverflowException('The order amounts are too large to share out exactly.');
        }
        $parts = [];
        $remainders = [];
        foreach ($weights as $index => $weight) {
            $parts[$index] = intdiv($total * $weight, $sum);
            $remainders[$index] = ($total * $weight) % $sum;
        }
        $left = $total - array_sum($parts);
        $order = array_keys($remainders);
        usort($order, static fn (int $a, int $b): int => [$remainders[$b], $a] <=> [$remainders[$a], $b]);
        foreach (array_slice($order, 0, $left) as $index) {
            ++$parts[$index];
        }

        return $parts;
    }
}
