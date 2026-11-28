<?php

namespace App\Dto;

/**
 * One cost code of the cost report, in minor units of the contract currency. Committed remaining is subcontract value
 * not yet approved; forecast at completion = actual + committed remaining + uncommitted forecast to complete.
 */
final class CostReportRow
{
    public int $budgetOriginal = 0;
    public int $budgetChanges = 0;
    public int $committed = 0;
    public int $actualLabor = 0;
    public int $actualExpenses = 0;
    public int $actualSubcontract = 0;
    public int $actualEquipment = 0;
    /** Vendor bills matched to purchase orders charged to the code. */
    public int $actualPurchases = 0;
    public int $forecastToComplete = 0;
    /** True when the forecast to complete is the default (rest of the budget), not an entered estimate. */
    public bool $forecastIsDefault = true;

    public function __construct(
        public readonly ?int $costCodeId,
        public readonly string $code,
        public readonly string $name,
    ) {
    }

    public function budget(): int { return $this->budgetOriginal + $this->budgetChanges; }
    public function actual(): int { return $this->actualLabor + $this->actualExpenses + $this->actualSubcontract + $this->actualEquipment + $this->actualPurchases; }
    public function committedRemaining(): int { return max(0, $this->committed - $this->actualSubcontract - $this->actualPurchases); }
    public function forecastAtCompletion(): int { return $this->actual() + $this->committedRemaining() + $this->forecastToComplete; }
    public function variance(): int { return $this->budget() - $this->forecastAtCompletion(); }

    public function add(self $other): void
    {
        $this->budgetOriginal += $other->budgetOriginal;
        $this->budgetChanges += $other->budgetChanges;
        $this->committed += $other->committed;
        $this->actualLabor += $other->actualLabor;
        $this->actualExpenses += $other->actualExpenses;
        $this->actualSubcontract += $other->actualSubcontract;
        $this->actualEquipment += $other->actualEquipment;
        $this->actualPurchases += $other->actualPurchases;
        $this->forecastToComplete += $other->forecastToComplete;
    }
}
