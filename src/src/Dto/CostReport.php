<?php

namespace App\Dto;

/** Cost control and revenue recognition (cost-to-cost percentage of completion) of one construction project. */
final class CostReport
{
    /**
     * @param list<CostReportRow> $rows cost codes in code order, then the unallocated row when it has cost
     * @param array<string, int> $excluded counts of approved records left out (other currency, no cost rate)
     */
    public function __construct(
        public readonly int $projectId,
        public readonly string $currency,
        public readonly array $rows,
        public readonly CostReportRow $totals,
        public readonly int $contractOriginal,
        public readonly int $approvedVariations,
        public readonly int $pendingVariations,
        public readonly int $certifiedToDate,
        public readonly ?int $percentCompleteBp,
        public readonly int $earnedRevenue,
        public readonly int $marginWarningPercent,
        public readonly array $excluded,
    ) {
    }

    public function contractValue(): int { return $this->contractOriginal + $this->approvedVariations; }
    public function forecastMargin(): int { return $this->contractValue() - $this->totals->forecastAtCompletion(); }
    /** Positive: billed ahead of the work done (billings in excess); negative: work done not yet billed. */
    public function overUnderBilling(): int { return $this->certifiedToDate - $this->earnedRevenue; }

    public function marginWarning(): bool
    {
        return $this->contractValue() > 0 && $this->forecastMargin() * 100 < $this->contractValue() * $this->marginWarningPercent;
    }
}
