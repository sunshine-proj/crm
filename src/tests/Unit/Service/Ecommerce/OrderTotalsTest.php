<?php

namespace App\Tests\Unit\Service\Ecommerce;

use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OrderTotals;
use PHPUnit\Framework\TestCase;

final class OrderTotalsTest extends TestCase
{
    private const VAT21_GROUP = ['treatment' => 'domestic', 'code' => 'LV-STD', 'rate_bp' => 2100, 'rounding' => 'per_rate_group', 'note' => ''];
    private const VAT21_LINE = ['treatment' => 'domestic', 'code' => 'LV-STD', 'rate_bp' => 2100, 'rounding' => 'per_line', 'note' => ''];
    private const UNTAXED = ['treatment' => 'untaxed', 'code' => null, 'rate_bp' => 0, 'rounding' => null, 'note' => ''];

    public function test_shares_always_add_up_and_go_to_the_largest_remainders(): void
    {
        self::assertSame([34, 33, 33], OrderTotals::share(100, [1, 1, 1]));
        self::assertSame([1, 0, 0], OrderTotals::share(1, [1, 1, 1]), 'ties go to the earlier line');
        self::assertSame([67, 33], OrderTotals::share(100, [2, 1]));
        self::assertSame([0, 0], OrderTotals::share(5, [0, 0]));
        foreach ([[997, [333, 334, 1, 999]], [1, [5, 7]], [123456, [7, 11, 13, 17, 19]]] as [$total, $weights]) {
            self::assertSame($total, array_sum(OrderTotals::share($total, $weights)));
        }
    }

    public function test_net_prices_with_discount_shipping_and_order_level_rounding(): void
    {
        $totals = (new OrderTotals())->calculate([1000, 2000, 333], 100, 495, false, self::VAT21_GROUP);
        self::assertSame([30, 60, 10], array_column($totals['lines'], 'discount_minor'));
        self::assertSame([970, 1940, 323], array_column($totals['lines'], 'net_minor'));
        self::assertSame(3233 + 495, $totals['net_minor']);
        self::assertSame(OrderTotals::taxOn(3728, 2100), $totals['tax_minor'], 'rounded once for the order');
        self::assertSame($totals['tax_minor'], array_sum(array_column($totals['lines'], 'tax_minor')) + $totals['shipping']['tax_minor'], 'shared out exactly');
        self::assertSame($totals['net_minor'] + $totals['tax_minor'], $totals['gross_minor']);
    }

    public function test_tax_inclusive_prices_keep_the_gross_the_customer_saw(): void
    {
        foreach ([self::VAT21_GROUP, self::VAT21_LINE] as $tax) {
            $totals = (new OrderTotals())->calculate([1210, 999, 1], 0, 499, true, $tax);
            self::assertSame(1210 + 999 + 1 + 499, $totals['gross_minor'], $tax['rounding']);
            foreach ($totals['lines'] as $line) {
                self::assertSame($line['charged_minor'], $line['net_minor'] + $line['tax_minor']);
            }
            self::assertSame(1000, $totals['lines'][0]['net_minor']);
        }
        self::assertSame(1210 - OrderTotals::netOfGross(1210, 2100), 210);
        self::assertSame(826, OrderTotals::netOfGross(999, 2100), '825.6 rounds up');
    }

    public function test_untaxed_orders_and_refusals(): void
    {
        $totals = (new OrderTotals())->calculate([500], 50, 100, true, self::UNTAXED);
        self::assertSame([550, 0, 550, null], [$totals['net_minor'], $totals['tax_minor'], $totals['gross_minor'], $totals['rounding']]);
        $this->expectException(EcommerceRefused::class);
        (new OrderTotals())->calculate([500], 501, 0, false, self::UNTAXED);
    }
}
