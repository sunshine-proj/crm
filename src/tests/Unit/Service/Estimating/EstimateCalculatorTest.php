<?php

namespace App\Tests\Unit\Service\Estimating;

use App\Entity\Client;
use App\Entity\Deal;
use App\Entity\Estimate;
use App\Entity\EstimateItem;
use App\Entity\EstimateSection;
use App\Entity\User;
use App\Service\Estimating\EstimateCalculator;
use PHPUnit\Framework\TestCase;

/** Build-up, markup, rounding and allocation rules of bills of quantities. */
final class EstimateCalculatorTest extends TestCase
{
    private EstimateCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new EstimateCalculator();
    }

    public function test_mul_div_is_exact_beyond_64_bit_products(): void
    {
        self::assertSame([6, 0], $this->calculator->mulDiv(4, 3, 2));
        self::assertSame([3, 1], $this->calculator->mulDiv(5, 2, 3));
        // 9e12 × 9e12 / 1e13 = 8.1e12, far beyond PHP_INT_MAX as an intermediate product.
        self::assertSame([8_100_000_000_000, 0], $this->calculator->mulDiv(9_000_000_000_000, 9_000_000_000_000, 10_000_000_000_000));
        self::assertSame([0, 0], $this->calculator->mulDiv(0, PHP_INT_MAX, 7));
        self::assertSame(2, $this->calculator->roundedMulDiv(3, 1, 2), 'half rounds up');
        self::assertSame(1, $this->calculator->roundedMulDiv(4, 1, 3));
    }

    public function test_mul_div_refuses_a_quotient_that_does_not_fit_and_bad_input(): void
    {
        $this->expectException(\OverflowException::class);
        $this->calculator->mulDiv(PHP_INT_MAX, 4, 2);
    }

    public function test_mul_div_rejects_negative_factors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->calculator->mulDiv(-1, 1, 1);
    }

    public function test_build_up_lines_apply_quantity_then_wastage(): void
    {
        // 85.00 per m³ × 0.105 m³ = 8.925 → 8.93; +5% wastage = 9.3765 → 9.38.
        self::assertSame(938, $this->calculator->lineCost(8500, 105, 500));
        self::assertSame(0, $this->calculator->lineCost(0, 1000, 10_000));
    }

    public function test_allocation_adds_up_exactly_by_largest_remainder(): void
    {
        self::assertSame([34, 33, 33], $this->calculator->allocate([1, 1, 1], 100), 'ties go to the earlier weight');
        self::assertSame([67, 33], $this->calculator->allocate([2, 1], 100));
        self::assertSame([0, 0], $this->calculator->allocate([0, 0], 10));
        self::assertSame([0, 0], $this->calculator->allocate([5, 5], 0));
        $shares = $this->calculator->allocate([333, 333, 334], 1);
        self::assertSame([0, 0, 1], $shares);
    }

    public function test_sections_mark_up_cost_and_items_carry_their_share(): void
    {
        $estimate = new Estimate(new Deal(new Client(), 'Tower'), 1, 'Tender', 'EUR', new User());
        $estimate->setMarkups(['overhead' => 1000, 'contingency' => 500, 'risk' => 0, 'profit' => 800]);
        $section = new EstimateSection($estimate, 'A', 'Substructure', 1);
        $concrete = (new EstimateItem($section, '1', 'Concrete', 'm3', 12_500, '01', 1))->price(null, [
            ['resource_id' => 1, 'code' => 'C30', 'name' => 'Concrete', 'kind' => 'material', 'unit' => 'm3', 'unit_price_minor' => 9500, 'wastage_bp' => 300, 'quantity_per_unit_milli' => 1000],
            ['resource_id' => 2, 'code' => 'LAB', 'name' => 'Labour', 'kind' => 'labour', 'unit' => 'h', 'unit_price_minor' => 4000, 'wastage_bp' => 0, 'quantity_per_unit_milli' => 1500],
        ]);
        $formwork = (new EstimateItem($section, '2', 'Formwork', 'm2', 40_000, '01', 2))->price(3333, []);
        $own = new EstimateSection($estimate, 'B', 'Extras', 2);
        $own->overrideMarkups(['overhead' => 0, 'contingency' => 0, 'risk' => 0, 'profit' => 0]);
        $extra = (new EstimateItem($own, '1', 'Sign', 'nr', 1000, '09', 1))->price(10_000, []);

        $priced = $this->calculator->price($estimate, [$section, $own], [spl_object_id($section) => [$concrete, $formwork], spl_object_id($own) => [$extra]]);
        [$a, $b] = $priced['sections'];
        // Concrete rate: 95.00 + 3% = 97.85 plus 1.5 h × 40.00 = 60.00 → 157.85; × 12.5 = 1973.125 → 1973.13.
        self::assertSame([15785, 197313], [$a['items'][0]['unit_rate'], $a['items'][0]['cost']]);
        // Formwork: 33.33 × 40 = 1333.20. Section cost 3306.33.
        self::assertSame([133320, 330633], [$a['items'][1]['cost'], $a['cost']]);
        // Overhead 10% = 330.63 (330.633), contingency 5% = 165.32 (165.3165), profit 8% of 3802.28 = 304.18 (304.1824).
        self::assertSame([33063, 16532, 0, 30418], [$a['overhead'], $a['contingency'], $a['risk'], $a['profit']]);
        self::assertSame(330633 + 33063 + 16532 + 30418, $a['price']);
        self::assertSame($a['price'], $a['items'][0]['price'] + $a['items'][1]['price'], 'item prices add up to the section price');
        self::assertSame([10_000, 10_000], [$b['cost'], $b['price']], 'a section with its own zero markups');
        self::assertSame($a['price'] + $b['price'], $priced['price']);
        self::assertSame($a['cost'] + $b['cost'], $priced['cost']);
    }
}
