<?php

namespace App\Service\Construction;

use App\Entity\ProjectStatus;
use App\Repository\ConstructionContractRepository;
use App\Repository\PunchItemRepository;
use App\Repository\RfiRepository;
use App\Repository\SubcontractAgreementRepository;
use App\Repository\SubcontractClaimRepository;

/**
 * Company view across construction contracts: contract value, certified to date and backlog, forecast cost and
 * margin, cost-to-cost progress and over/under billing, client retention held and subcontractor retention withheld,
 * open RFIs and punch items. Totals are per currency; nothing is converted.
 */
final class PortfolioService
{
    public function __construct(
        private readonly ConstructionContractRepository $contracts,
        private readonly CostControlService $costControl,
        private readonly ProgressBillingService $billing,
        private readonly SubcontractAgreementRepository $agreements,
        private readonly SubcontractClaimRepository $claims,
        private readonly RfiRepository $rfis,
        private readonly PunchItemRepository $punchItems,
        private readonly ConstructionMoney $money,
    ) {
    }

    /** @return array{projects: list<array<string, mixed>>, totals: list<array<string, mixed>>} */
    public function overview(bool $includeFinished): array
    {
        $projects = [];
        $totals = [];
        foreach ($this->contracts->findBy([], ['id' => 'ASC']) as $contract) {
            $project = $contract->getProject();
            if (!$includeFinished && in_array($project->getStatus(), [ProjectStatus::Completed, ProjectStatus::Cancelled], true)) {
                continue;
            }
            $report = $this->costControl->report($project);
            $retentionPayable = 0;
            foreach ($this->agreements->findForProject($project) as $agreement) {
                $retentionPayable += $this->claims->latestApproved($agreement)?->getRetentionMinor() ?? 0;
            }
            $punch = $this->punchItems->countByStatus($project);
            $row = [
                'contract' => $report->contractValue(),
                'certified' => $report->certifiedToDate,
                'backlog' => $report->contractValue() - $report->certifiedToDate,
                'forecast_cost' => $report->totals->forecastAtCompletion(),
                'actual_cost' => $report->totals->actual(),
                'margin' => $report->forecastMargin(),
                'retention_receivable' => $this->billing->retention($project)['held'],
                'retention_payable' => $retentionPayable,
                'over_under_billing' => $report->overUnderBilling(),
            ];
            $currency = $contract->getCurrency();
            foreach ($row as $key => $minor) {
                $totals[$currency][$key] = ($totals[$currency][$key] ?? 0) + $minor;
            }
            $projects[] = [
                'project_id' => $project->getId(),
                'project_title' => $project->getTitle(),
                'client_title' => $project->getClient()?->getTitle(),
                'status' => $project->getStatus()->value,
                'currency' => $currency,
                'percent_complete' => $report->percentCompleteBp !== null ? $this->money->formatPercent($report->percentCompleteBp) : null,
                'margin_warning' => $report->marginWarning(),
                'open_rfis' => count($this->rfis->findForProject($project, 'open')),
                'open_punch_items' => $punch['open'] + $punch['ready_for_inspection'],
                'practical_completion_date' => $contract->getPracticalCompletionDate()?->format('Y-m-d'),
            ] + array_map($this->money->format(...), $row);
        }
        $totalRows = [];
        foreach ($totals as $currency => $values) {
            $totalRows[] = ['currency' => $currency] + array_map($this->money->format(...), $values);
        }

        return ['projects' => $projects, 'totals' => $totalRows];
    }
}
