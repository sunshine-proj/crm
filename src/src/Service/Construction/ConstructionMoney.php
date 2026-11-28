<?php

namespace App\Service\Construction;

/**
 * Decimal-string boundary for construction amounts, which unlike invoice lines may be negative (omissions in a
 * change order, budget reductions). Amounts are integer minor units; percentages are basis points (1% = 100 bp).
 * Shares round half away from zero, so a retention of 5% on 0.10 is 0.01 and on -0.10 is -0.01.
 */
final class ConstructionMoney
{
    /** Largest single amount accepted at the API boundary (1e12 minor units = 10 billion), so sums and shares stay in range. */
    public const MAX_ABS_MINOR = 1_000_000_000_000;

    public function parse(string $amount, bool $allowNegative = false): ?int
    {
        if (!preg_match('/^(-)?(0|[1-9]\d{0,10})(?:\.(\d{1,2}))?$/D', $amount, $matches)) {
            return null;
        }
        $negative = $matches[1] === '-';
        if ($negative && !$allowNegative) {
            return null;
        }
        $minor = (int) $matches[2] * 100 + (int) str_pad($matches[3] ?? '', 2, '0');
        if ($minor > self::MAX_ABS_MINOR) {
            return null;
        }

        return $negative ? -$minor : $minor;
    }

    public function format(int $minor): string
    {
        $absolute = abs($minor);

        return ($minor < 0 ? '-' : '').intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    /** "12.5" units as thousandths (12500), up to 999999999.999; null when invalid. */
    public function parseQuantity(string $quantity): ?int
    {
        if (!preg_match('/^(0|[1-9]\d{0,8})(?:\.(\d{1,3}))?$/D', trim($quantity), $matches)) {
            return null;
        }

        return (int) $matches[1] * 1000 + (int) str_pad($matches[2] ?? '', 3, '0');
    }

    public function formatQuantity(int $milli): string
    {
        return intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
    }

    /** "5", "5.5" or "5.25" percent as basis points within 0..$maxBp; null when invalid. */
    public function parsePercent(string $percent, int $maxBp = 10_000): ?int
    {
        if (!preg_match('/^(0|[1-9]\d{0,2})(?:\.(\d{1,2}))?$/D', $percent, $matches)) {
            return null;
        }
        $bp = (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');

        return $bp <= $maxBp ? $bp : null;
    }

    public function formatPercent(int $bp): string
    {
        return intdiv($bp, 100).'.'.str_pad((string) ($bp % 100), 2, '0', STR_PAD_LEFT);
    }

    /** $minor × $bp / 10000, rounded half away from zero. */
    public function share(int $minor, int $bp): int
    {
        if ($bp < 0 || $bp > 10_000) {
            throw new \InvalidArgumentException('Share needs basis points from 0 to 10000.');
        }
        if (abs($minor) > intdiv(PHP_INT_MAX - 5_000, 10_000)) {
            throw new \OverflowException('Amount is too large to calculate a share of.');
        }
        $absolute = intdiv(abs($minor) * $bp + 5_000, 10_000);

        return $minor < 0 ? -$absolute : $absolute;
    }

    /** $part / $whole in basis points (0..10000), rounded half up; null when the whole is not positive. */
    public function ratioBp(int $part, int $whole): ?int
    {
        if ($whole <= 0) {
            return null;
        }
        $part = max(0, min($part, $whole));
        if ($part > intdiv(PHP_INT_MAX - $whole, 10_000)) {
            throw new \OverflowException('Amount is too large to calculate a ratio of.');
        }

        return intdiv($part * 10_000 + intdiv($whole, 2), $whole);
    }
}
