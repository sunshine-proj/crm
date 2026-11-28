<?php

namespace App\Service\Construction;

use App\Dto\CostReport;
use App\Dto\CostReportRow;
use App\Entity\ChangeOrder;
use App\Entity\Project;
use App\Repository\BackChargeRepository;
use App\Repository\ChangeOrderRepository;
use App\Repository\ContractItemRepository;
use App\Repository\CostCodeRepository;
use App\Repository\EquipmentCostRepository;
use App\Repository\EquipmentUsageRepository;
use App\Repository\ExpenseRepository;
use App\Repository\PayableBillRepository;
use App\Repository\PurchaseOrderRepository;
use App\Repository\PaymentApplicationRepository;
use App\Repository\SubcontractAgreementRepository;
use App\Repository\SubcontractClaimRepository;
use App\Repository\TimeEntryRepository;
use App\Service\Estimating\EstimateCalculator;
use App\Service\Module\ModuleGate;

/**
 * Budget, committed, actual and forecast cost per cost code, and revenue recognised over time by the cost-to-cost
 * method: percent complete = actual cost / forecast cost at completion, earned revenue = contract value × percent.
 *
 * Actual cost is approved time (rate snapshots of entries whose task has the cost code), approved expenses and
 * approved subcontractor claims, all in the contract currency; records in other currencies are counted, not converted.
 */
final class CostControlService
{
    public function __construct(
        private readonly ContractService $contracts,
        private readonly BudgetAdjustments $adjustments,
        private readonly CostCodeRepository $costCodes,
        private readonly ContractItemRepository $items,
        private readonly ChangeOrderRepository $changeOrderRepository,
        private readonly TimeEntryRepository $timeEntries,
        private readonly ExpenseRepository $expenses,
        private readonly SubcontractAgreementRepository $agreements,
        private readonly SubcontractClaimRepository $claims,
        private readonly PaymentApplicationRepository $applications,
        private readonly ConstructionMoney $money,
        private readonly ModuleGate $modules,
        private readonly EquipmentUsageRepository $equipmentUsage,
        private readonly EquipmentCostRepository $equipmentCosts,
        private readonly PurchaseOrderRepository $purchaseOrders,
        private readonly PayableBillRepository $bills,
        private readonly BackChargeRepository $backCharges,
        private readonly EstimateCalculator $calculator,
    ) {
    }

    public function report(Project $project): CostReport
    {
        $contract = $this->contracts->contractFor($project);
        $currency = $contract->getCurrency();
        $projectId = (int) $project->getId();

        /** @var array<int, CostReportRow> $rows */
        $rows = [];
        $codes = $this->costCodes->findForProject($project);
        foreach ($codes as $costCode) {
            $row = new CostReportRow((int) $costCode->getId(), $costCode->getCode(), $costCode->getName());
            $row->budgetOriginal = $costCode->getBudgetMinor();
            $rows[(int) $costCode->getId()] = $row;
        }
        $unallocated = new CostReportRow(null, '—', 'Not allocated to a cost code');
        $rowFor = static fn (?int $id): CostReportRow => $id !== null && isset($rows[$id]) ? $rows[$id] : $unallocated;

        foreach ($this->adjustments->forProject($project) as $costCodeId => $adjustment) {
            $rowFor($costCodeId)->budgetChanges += $adjustment;
        }

        $excluded = ['time_entries_other_currency' => 0, 'time_entries_without_cost_rate' => 0, 'expenses_other_currency' => 0];
        foreach ($this->timeEntries->approvedCostByCostCode($projectId) as $group) {
            if ($group['currency'] === null) {
                $excluded['time_entries_without_cost_rate'] += $group['entries'];
            } elseif ($group['currency'] !== $currency) {
                $excluded['time_entries_other_currency'] += $group['entries'];
            } else {
                $rowFor($group['cost_code_id'])->actualLabor += $group['cost'];
            }
        }
        foreach ($this->expenses->approvedCostByCostCode($projectId) as $group) {
            if ($group['currency'] !== $currency) {
                $excluded['expenses_other_currency'] += $group['entries'];
            } else {
                $rowFor($group['cost_code_id'])->actualExpenses += $group['cost'];
            }
        }

        $excluded['equipment_other_currency'] = 0;
        foreach ([...$this->equipmentUsage->chargesByCostCode($project), ...$this->equipmentCosts->chargesByCostCode($project)] as $group) {
            if ($group['currency'] !== $currency) {
                ++$excluded['equipment_other_currency'];
            } else {
                $rowFor($group['cost_code_id'])->actualEquipment += $group['amount'];
            }
        }

        // Purchase orders charged to cost codes: the order value is committed, bills matched to it are actual.
        foreach ($this->purchaseOrders->findBy(['project' => $project]) as $order) {
            if ($order->getCurrency() !== $currency || !in_array($order->getStatus(), ['open', 'partially_received', 'received', 'closed'], true)) {
                continue;
            }
            $row = $rowFor($order->getCostCode()?->getId());
            $billed = array_sum(array_map(static fn ($bill): int => $bill->getTotalMinor(), $this->bills->findBy(['purchaseOrder' => $order])));
            $row->committed += max($order->getTotalMinor(), $billed);
            $row->actualPurchases += $billed;
        }

        $approvedByAgreement = $this->claims->approvedToDateByAgreement($project);
        $recovered = [];
        $projectAgreements = $this->agreements->findForProject($project);
        foreach ($projectAgreements === [] ? [] : $this->backCharges->findBy(['agreement' => $projectAgreements, 'status' => ['open', 'deducted']]) as $charge) {
            $recovered[(int) $charge->getAgreement()->getId()] = ($recovered[(int) $charge->getAgreement()->getId()] ?? 0) + $charge->getAmountMinor();
        }
        foreach ($projectAgreements as $agreement) {
            $approved = $approvedByAgreement[(int) $agreement->getId()] ?? 0;
            // A closed subcontract commits only what was approved; the rest is released. Back-charges recover cost
            // from the subcontractor: they lower actual and committed cost alike.
            $back = $recovered[(int) $agreement->getId()] ?? 0;
            $committed = ($agreement->isActive() ? $agreement->getValueMinor() : $approved) - $back;
            $actual = $approved - $back;
            $split = $agreement->effectiveSplit();
            $weights = array_column($split, 'value_minor');
            foreach ([$committed, $actual] as $index => $total) {
                $shares = $total >= 0 ? $this->calculator->allocate($weights, $total) : array_map(static fn (int $share): int => -$share, $this->calculator->allocate($weights, -$total));
                foreach ($split as $position => $line) {
                    $row = $rowFor($line['cost_code_id']);
                    if ($index === 0) {
                        $row->committed += $shares[$position];
                    } else {
                        $row->actualSubcontract += $shares[$position];
                    }
                }
            }
        }

        foreach ($codes as $costCode) {
            $row = $rows[(int) $costCode->getId()];
            $entered = $costCode->getForecastToCompleteMinor();
            $row->forecastIsDefault = $entered === null;
            $row->forecastToComplete = $entered ?? max(0, $row->budget() - $row->actual() - $row->committedRemaining());
        }

        $list = array_values($rows);
        if ($unallocated->actual() !== 0 || $unallocated->committed !== 0 || $unallocated->budgetChanges !== 0) {
            $unallocated->forecastIsDefault = false;
            $list[] = $unallocated;
        }
        $totals = new CostReportRow(null, 'total', 'Total');
        foreach ($list as $row) {
            $totals->add($row);
        }

        $original = 0;
        $variations = 0;
        foreach ($this->items->findForContract($contract) as $item) {
            if ($item->isVariation()) {
                $variations += $item->getAmountMinor();
            } else {
                $original += $item->getAmountMinor();
            }
        }
        $pending = array_sum(array_map(static fn (ChangeOrder $order): int => $order->getRevenueMinor(), $this->changeOrderRepository->findForProject($project, 'submitted')));
        $percent = $this->money->ratioBp($totals->actual(), $totals->forecastAtCompletion());
        $contractValue = $original + $variations;
        $earned = $percent !== null && $contractValue > 0 ? $this->money->share($contractValue, $percent) : 0;

        return new CostReport(
            $projectId,
            $currency,
            $list,
            $totals,
            $original,
            $variations,
            $pending,
            $this->applications->latestCertified($project)?->getCertifiedMinor() ?? 0,
            $percent,
            $earned,
            (int) $this->modules->setting('construction', 'margin_warning_percent'),
            $excluded,
        );
    }

    /**
     * Source records behind one cost-report row: approved time per task, approved expenses and subcontracts of the
     * cost code (null: the unallocated row), in the contract currency. Time is summed per task, never per person.
     *
     * @return array<string, mixed>
     */
    public function sources(Project $project, ?int $costCodeId): array
    {
        $contract = $this->contracts->contractFor($project);
        $currency = $contract->getCurrency();
        $known = array_map(static fn ($code): int => (int) $code->getId(), $this->costCodes->findForProject($project));
        if ($costCodeId !== null && !in_array($costCodeId, $known, true)) {
            throw ConstructionRefused::notFound('Cost code not found on this project.');
        }
        $matches = static fn (?int $id): bool => $costCodeId === null ? ($id === null || !in_array($id, $known, true)) : $id === $costCodeId;
        $time = [];
        foreach ($this->timeEntries->approvedCostByTask((int) $project->getId()) as $row) {
            if ($matches($row['cost_code_id']) && ($row['currency'] === $currency || $row['currency'] === null)) {
                $time[] = ['task_id' => $row['task_id'], 'task_title' => $row['task_title'] ?? 'No task', 'minutes' => $row['minutes'], 'cost' => $row['currency'] === null ? null : $this->money->format($row['cost'])];
            }
        }
        $expenses = [];
        foreach ($this->expenses->findFiltered((int) $project->getId(), 'approved') as $expense) {
            if ($expense->getCurrency() === $currency && $matches($expense->getCostCode()?->getId())) {
                $expenses[] = ['id' => $expense->getId(), 'expense_date' => $expense->getExpenseDate()->format('Y-m-d'), 'description' => $expense->getDescription(), 'submitter_email' => $expense->getSubmitter()->getUserIdentifier(), 'amount' => $this->money->format($expense->getAmountMinor())];
            }
        }
        $approved = $this->claims->approvedToDateByAgreement($project);
        $subcontracts = [];
        foreach ($this->agreements->findForProject($project) as $agreement) {
            if ($costCodeId !== null && in_array($costCodeId, array_column($agreement->effectiveSplit(), 'cost_code_id'), true)) {
                $subcontracts[] = ['id' => $agreement->getId(), 'reference' => $agreement->getReference(), 'title' => $agreement->getTitle(), 'supplier_name' => $agreement->getSupplier()->getName(), 'status' => $agreement->getStatus(), 'value' => $this->money->format($agreement->getValueMinor()), 'approved_to_date' => $this->money->format($approved[(int) $agreement->getId()] ?? 0)];
            }
        }

        return ['cost_code_id' => $costCodeId, 'currency' => $currency, 'time_by_task' => $time, 'expenses' => $expenses, 'subcontracts' => $subcontracts];
    }

    /** @return array<string, mixed> */
    public function toArray(CostReport $report): array
    {
        $row = fn (CostReportRow $row): array => [
            'cost_code_id' => $row->costCodeId,
            'code' => $row->code,
            'name' => $row->name,
            'budget_original' => $this->money->format($row->budgetOriginal),
            'budget_changes' => $this->money->format($row->budgetChanges),
            'budget' => $this->money->format($row->budget()),
            'committed' => $this->money->format($row->committed),
            'committed_remaining' => $this->money->format($row->committedRemaining()),
            'actual_labor' => $this->money->format($row->actualLabor),
            'actual_expenses' => $this->money->format($row->actualExpenses),
            'actual_subcontract' => $this->money->format($row->actualSubcontract),
            'actual_equipment' => $this->money->format($row->actualEquipment),
            'actual_purchases' => $this->money->format($row->actualPurchases),
            'actual' => $this->money->format($row->actual()),
            'forecast_to_complete' => $this->money->format($row->forecastToComplete),
            'forecast_is_default' => $row->forecastIsDefault,
            'forecast_at_completion' => $this->money->format($row->forecastAtCompletion()),
            'variance' => $this->money->format($row->variance()),
            'over_budget' => $row->variance() < 0,
        ];

        return [
            'project_id' => $report->projectId,
            'currency' => $report->currency,
            'rows' => array_map($row, $report->rows),
            'totals' => $row($report->totals),
            'revenue' => [
                'contract_original' => $this->money->format($report->contractOriginal),
                'approved_variations' => $this->money->format($report->approvedVariations),
                'contract_value' => $this->money->format($report->contractValue()),
                'pending_variations' => $this->money->format($report->pendingVariations),
                'percent_complete' => $report->percentCompleteBp !== null ? $this->money->formatPercent($report->percentCompleteBp) : null,
                'earned_revenue' => $this->money->format($report->earnedRevenue),
                'certified_to_date' => $this->money->format($report->certifiedToDate),
                'over_under_billing' => $this->money->format($report->overUnderBilling()),
                'forecast_margin' => $this->money->format($report->forecastMargin()),
                'margin_warning' => $report->marginWarning(),
                'margin_warning_percent' => $report->marginWarningPercent,
            ],
            'excluded' => $report->excluded,
            'basis' => 'Actual cost: approved time at its cost-rate snapshot (charged to the cost code of the entry\'s task), approved expenses, approved subcontractor claims and equipment charges (usage at the internal rate, plus running costs charged to the project), in the contract currency only. Budget: original plus approved change orders and approved budget transfers. Committed: active subcontract values and purchase orders charged to the code (bills matched to them are actual). Forecast at completion = actual + committed not yet claimed + forecast to complete (default: the rest of the budget). Percent complete = actual / forecast at completion (cost-to-cost); earned revenue = contract value × percent complete; over/under billing = certified to date − earned revenue. Pending change orders are not in the contract value.',
        ];
    }
}
