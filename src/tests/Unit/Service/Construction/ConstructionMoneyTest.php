<?php

namespace App\Tests\Unit\Service\Construction;

use App\Service\Construction\ConstructionMoney;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConstructionMoneyTest extends TestCase
{
    private ConstructionMoney $money;

    protected function setUp(): void
    {
        $this->money = new ConstructionMoney();
    }

    /** @return iterable<string, array{string, bool, int|null}> */
    public static function amounts(): iterable
    {
        yield 'whole' => ['12', false, 1200];
        yield 'one decimal' => ['12.5', false, 1250];
        yield 'two decimals' => ['0.07', false, 7];
        yield 'negative allowed' => ['-1000.25', true, -100025];
        yield 'negative refused' => ['-1.00', false, null];
        yield 'three decimals' => ['1.005', true, null];
        yield 'leading zero' => ['01.00', true, null];
        yield 'text' => ['ten', true, null];
        yield 'negative zero' => ['-0', true, 0];
        yield 'at the limit' => ['10000000000.00', false, 1_000_000_000_000];
        yield 'above the limit' => ['10000000000.01', false, null];
        yield 'too many digits' => ['100000000000', false, null];
    }

    #[DataProvider('amounts')]
    public function test_parses_decimal_strings_to_minor_units(string $input, bool $allowNegative, ?int $expected): void
    {
        self::assertSame($expected, $this->money->parse($input, $allowNegative));
    }

    public function test_formats_signed_amounts(): void
    {
        self::assertSame(['0.00', '0.05', '-0.05', '-1.50', '1234.56'], array_map($this->money->format(...), [0, 5, -5, -150, 123456]));
    }

    public function test_percentages_are_basis_points_within_a_ceiling(): void
    {
        self::assertSame([500, 525, 0, 2000, null, null, null], [
            $this->money->parsePercent('5'), $this->money->parsePercent('5.25'), $this->money->parsePercent('0'),
            $this->money->parsePercent('20', 2000), $this->money->parsePercent('20.01', 2000), $this->money->parsePercent('-1'), $this->money->parsePercent('5.255'),
        ]);
        self::assertSame(['5.00', '12.34'], [$this->money->formatPercent(500), $this->money->formatPercent(1234)]);
    }

    public function test_shares_round_half_away_from_zero(): void
    {
        self::assertSame(1400_00, $this->money->share(28000_00, 500));
        self::assertSame(1, $this->money->share(10, 500), '0.5 minor rounds up');
        self::assertSame(-1, $this->money->share(-10, 500), 'and away from zero when negative');
        self::assertSame(0, $this->money->share(9, 500));
        self::assertSame(0, $this->money->share(123456, 0));
        $this->expectException(\InvalidArgumentException::class);
        $this->money->share(100, 10_001);
    }

    public function test_share_refuses_amounts_that_would_overflow(): void
    {
        $this->expectException(\OverflowException::class);
        $this->money->share(PHP_INT_MAX, 500);
    }

    public function test_ratio_is_clamped_and_rounded(): void
    {
        self::assertSame(12, $this->money->ratioBp(11500, 9409000), '0.1222% rounds to 0.12%');
        self::assertSame(10_000, $this->money->ratioBp(200, 100), 'cost above the forecast counts as complete');
        self::assertSame(0, $this->money->ratioBp(-5, 100));
        self::assertNull($this->money->ratioBp(5, 0));
        self::assertSame(3333, $this->money->ratioBp(1, 3));
    }
}
