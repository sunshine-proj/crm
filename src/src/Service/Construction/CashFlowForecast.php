<?php

namespace App\Service\Construction;

use App\Entity\ProjectStatus;
use App\Repository\ConstructionContractRepository;
use App\Repository\InvoiceRepository;
use App\Repository\PayablePaymentRepository;
use App\Repository\SubcontractAgreementRepository;
use App\Repository\SubcontractClaimRepository;
use App\Service\Estimating\EstimateCalculator;
use App\Service\InvoiceSettlement;

/**
 * Monthly cash forecast across active construction contracts, per currency. An estimate, not a ledger figure:
 * - in: open invoice balances by due month (overdue in the first month), then the work still to certify (net of
 *   retention) spread evenly until the project's planned end;
 * - out: unpaid subcontractor bills by due month, then committed subcontract value not yet claimed and the uncommitted
 *   forecast to complete spread the same way.
 * Amounts beyond the horizon are shown as "later". Even spreads use exact integer allocation.
 */
final class CashFlowForecast
{
    public function __construct(
        private readonly ConstructionContractRepository $contracts,
        private readonly CostControlService $costControl,
        private readonly InvoiceRepository $invoices,
        private readonly InvoiceSettlement $settlement,
        private readonly SubcontractAgreementRepository $agreements,
        private readonly SubcontractClaimRepository $claims,
        private readonly PayablePaymentRepository $billPayments,
        private readonly EstimateCalculator $calculator,
        private readonly ConstructionMoney $money,
    ) {
    }

    /** @return list<array<string, mixed>> one block per currency */
    public function forecast(\DateTimeImmutable $today, int $months): array
    {
        if ($months < 3 || $months > 24) {
            throw ConstructionRefused::invalid('Forecast 3 to 24 months.');
        }
        $first = $today->modify('first day of this month')->setTime(0, 0);
        $keys = [];
        for ($i = 0; $i < $months; ++$i) {
            $keys[] = $first->modify(sprintf('+%d months', $i))->format('Y-m');
        }
        $blocks = [];
        foreach ($this->contracts->findAll() as $contract) {
            $project = $contract->getProject();
            if (in_array($project->getStatus(), [ProjectStatus::Completed, ProjectStatus::Cancelled], true)) {
                continue;
            }
            $currency = $contract->getCurrency();
            $blocks[$currency] ??= ['in' => array_fill_keys([...$keys, 'later'], 0), 'out' => array_fill_keys([...$keys, 'later'], 0)];
            $bucket = static fn (?\DateTimeImmutable $date): string => $date === null || $date->format('Y-m') <= $keys[0] ? $keys[0] : (in_array($date->format('Y-m'), $keys, true) ? $date->format('Y-m') : 'later');

            foreach ($this->invoices->findBy(['project' => $project]) as $invoice) {
                if (in_array($invoice->getStatus(), ['issued', 'partially_paid'], true) && $invoice->getCurrency() === $currency) {
                    $blocks[$currency]['in'][$bucket($invoice->getDueDate() ?? $invoice->getInvoiceDate())] += $this->settlement->balanceDueMinor($invoice);
                }
            }
            $report = $this->costControl->report($project);
            $toCertify = max(0, $report->contractValue() - $report->certifiedToDate);
            $spreadMonths = $this->spreadMonths($keys, $project->getEndDate(), $first);
            $this->spread($blocks[$currency]['in'], $toCertify - $this->money->share($toCertify, $contract->getRetentionBp()), $spreadMonths);

            foreach ($this->agreements->findForProject($project) as $agreement) {
                foreach ($this->claims->findForAgreement($agreement) as $claim) {
                    $bill = $claim->getPayableBill();
                    if ($bill !== null) {
                        $open = $bill->getTotalMinor() - $this->billPayments->sumMinorForBill((int) $bill->getId());
                        if ($open > 0) {
                            $blocks[$currency]['out'][$bucket($bill->getDueDate() ?? $bill->getBillDate())] += $open;
                        }
                    }
                }
            }
            $this->spread($blocks[$currency]['out'], $report->totals->committedRemaining() + $report->totals->forecastToComplete, $spreadMonths);
        }
        $result = [];
        foreach ($blocks as $currency => $block) {
            $running = 0;
            $rows = [];
            foreach ([...$keys, 'later'] as $key) {
                $net = $block['in'][$key] - $block['out'][$key];
                $running += $net;
                $rows[] = ['month' => $key, 'in' => $this->money->format($block['in'][$key]), 'out' => $this->money->format($block['out'][$key]), 'net' => $this->money->format($net), 'cumulative' => $this->money->format($running)];
            }
            $result[] = ['currency' => $currency, 'months' => $rows];
        }

        return $result;
    }

    /** @param list<string> $keys @return list<string> months the remaining work is spread over (may include "later") */
    private function spreadMonths(array $keys, ?\DateTimeImmutable $end, \DateTimeImmutable $first): array
    {
        $months = array_slice($keys, 1);
        if ($end === null || $end < $first) {
            return $months === [] ? [$keys[0]] : $months;
        }
        $endKey = $end->format('Y-m');
        $within = array_values(array_filter($months, static fn (string $key): bool => $key <= $endKey));
        if ($endKey > end($keys)) {
            $within[] = 'later';
        }

        return $within === [] ? [$keys[0]] : $within;
    }

    /** @param array<string, int> $bucket @param list<string> $months */
    private function spread(array &$bucket, int $amount, array $months): void
    {
        if ($amount <= 0) {
            return;
        }
        foreach ($this->calculator->allocate(array_fill(0, count($months), 1), $amount) as $index => $share) {
            $bucket[$months[$index]] += $share;
        }
    }
}
