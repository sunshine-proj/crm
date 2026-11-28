<?php

namespace App\Service\Construction;

use App\Entity\Invoice;
use App\Entity\PaymentApplication;
use App\Entity\Project;
use App\Entity\RevenueRecognitionEntry;
use App\Entity\SubcontractClaim;
use App\Entity\User;
use App\Repository\ConstructionContractRepository;
use App\Repository\RetentionReleaseRepository;
use App\Repository\RevenueRecognitionEntryRepository;
use App\Service\FinancePostingService;
use App\Service\Module\ModuleGate;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Construction postings on top of the ordinary invoice and vendor-bill postings, active once the four construction
 * accounts are mapped (retention receivable, retention payable, advance received, contract WIP):
 * - certificate (source construction_certificate, on the certification date): retention withheld this period
 *   Dr retention receivable / Cr revenue, advance recovered this period Dr advance received / Cr revenue;
 * - issued advance invoice (construction_advance_reclass): Dr revenue / Cr advance received for its net amount;
 * - issued retention-release invoice (construction_retention_release): Dr revenue / Cr retention receivable;
 * - billed subcontractor claim (subcontract_retention): retention withheld this period Dr project expense / Cr retention payable;
 * - revenue recognition run (construction_revenue_recognition): change in earned − certified to contract WIP.
 * Until the accounts are mapped nothing is posted and the reconciliation does not expect these postings.
 */
final class ConstructionLedger
{
    public const ROLES = ['retention_receivable', 'retention_payable', 'advance_received', 'contract_wip'];

    public function __construct(
        private readonly FinancePostingService $postings,
        private readonly ModuleGate $modules,
        private readonly ConstructionContractRepository $contracts,
        private readonly RetentionReleaseRepository $releases,
        private readonly RevenueRecognitionEntryRepository $recognitions,
        private readonly CostControlService $costControl,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function isActive(): bool
    {
        if (!$this->modules->isEnabled('accounting')) {
            return false;
        }
        $mappings = $this->postings->accountMappings();
        foreach (self::ROLES as $role) {
            if (($mappings[$role] ?? null) === null) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: int, 1: int} retention and advance recovery added by the certificate */
    public function certificateIncrements(PaymentApplication $application): array
    {
        return [
            (int) $application->getRetentionMinor() - $application->getPreviousRetentionMinor(),
            (int) $application->getAdvanceRecoveredMinor() - $application->getPreviousAdvanceRecoveredMinor(),
        ];
    }

    /** Call inside the certification transaction, after the application is certified. */
    public function postCertificate(PaymentApplication $application): void
    {
        if (!$this->isActive()) {
            return;
        }
        [$retention, $advance] = $this->certificateIncrements($application);
        $lines = [];
        if ($retention > 0) {
            $lines[] = ['role' => 'retention_receivable', 'debit_minor' => $retention, 'credit_minor' => 0, 'memo' => 'Retention withheld'];
            $lines[] = ['role' => 'revenue', 'debit_minor' => 0, 'credit_minor' => $retention, 'memo' => 'Revenue certified, withheld as retention'];
        } elseif ($retention < 0) {
            $lines[] = ['role' => 'revenue', 'debit_minor' => -$retention, 'credit_minor' => 0, 'memo' => 'Certified value reduced'];
            $lines[] = ['role' => 'retention_receivable', 'debit_minor' => 0, 'credit_minor' => -$retention, 'memo' => 'Retention reduced'];
        }
        if ($advance > 0) {
            $lines[] = ['role' => 'advance_received', 'debit_minor' => $advance, 'credit_minor' => 0, 'memo' => 'Advance recovered'];
            $lines[] = ['role' => 'revenue', 'debit_minor' => 0, 'credit_minor' => $advance, 'memo' => 'Revenue certified, settled by the advance'];
        }
        if ($lines === []) {
            return;
        }
        $this->post('construction_certificate', (int) $application->getId(), $application->getCertifiedOn() ?? new \DateTimeImmutable('today'), $application->getCurrency(), 'Certificate '.$application->getReference().' '.$application->getProject()->getTitle(), $lines);
    }

    /** Call inside the invoice-issue transaction: reclassifies advance and retention-release invoices. */
    public function postInvoiceIssue(Invoice $invoice): void
    {
        if (!$this->isActive() || $invoice->getNetMinor() < 1) {
            return;
        }
        if ($this->contracts->count(['advanceInvoice' => $invoice]) > 0) {
            $this->post('construction_advance_reclass', (int) $invoice->getId(), $invoice->getInvoiceDate(), $invoice->getCurrency(), 'Advance invoice '.$invoice->getInvoiceNumber(), [
                ['role' => 'revenue', 'debit_minor' => $invoice->getNetMinor(), 'credit_minor' => 0, 'memo' => 'Advance is not revenue yet'],
                ['role' => 'advance_received', 'debit_minor' => 0, 'credit_minor' => $invoice->getNetMinor(), 'memo' => 'Advance received'],
            ]);
        }
        if ($this->releases->count(['invoice' => $invoice]) > 0) {
            $this->post('construction_retention_release', (int) $invoice->getId(), $invoice->getInvoiceDate(), $invoice->getCurrency(), 'Retention release '.$invoice->getInvoiceNumber(), [
                ['role' => 'revenue', 'debit_minor' => $invoice->getNetMinor(), 'credit_minor' => 0, 'memo' => 'Revenue already recognised on the certificates'],
                ['role' => 'retention_receivable', 'debit_minor' => 0, 'credit_minor' => $invoice->getNetMinor(), 'memo' => 'Retention invoiced'],
            ]);
        }
    }

    public function claimRetentionIncrement(SubcontractClaim $claim): int
    {
        return (int) $claim->getRetentionMinor() - $claim->getPreviousRetentionMinor();
    }

    /** Call inside the claim-billing transaction. */
    public function postClaimRetention(SubcontractClaim $claim, \DateTimeImmutable $date): void
    {
        $retention = $this->claimRetentionIncrement($claim);
        if (!$this->isActive() || $retention < 1) {
            return;
        }
        $this->post('subcontract_retention', (int) $claim->getId(), $date, $claim->getAgreement()->getCurrency(), sprintf('Retention %s claim %d', $claim->getAgreement()->getReference(), $claim->getNumber()), [
            ['role' => 'project_expense', 'debit_minor' => $retention, 'credit_minor' => 0, 'memo' => 'Subcontract cost withheld as retention'],
            ['role' => 'retention_payable', 'debit_minor' => 0, 'credit_minor' => $retention, 'memo' => 'Retention payable to the subcontractor'],
        ]);
    }

    /** Records a revenue recognition run and posts the change in the WIP position. */
    public function recognise(Project $project, \DateTimeImmutable $asOf, User $actor, \DateTimeImmutable $today): RevenueRecognitionEntry
    {
        if (!$this->isActive()) {
            throw new ConstructionRefused('Map the four construction accounts under Finance before posting revenue recognition.');
        }
        if ($asOf > $today) {
            throw ConstructionRefused::invalid('Revenue cannot be recognised for a future date.');
        }
        $previous = $this->recognitions->latest($project);
        if ($previous !== null && $asOf < $previous->getAsOf()) {
            throw ConstructionRefused::invalid(sprintf('The last run was on %s; runs move forward in time.', $previous->getAsOf()->format('Y-m-d')));
        }
        $report = $this->costControl->report($project);
        $entry = new RevenueRecognitionEntry($project, $asOf, $report->currency, $report->percentCompleteBp, $report->earnedRevenue, $report->certifiedToDate, $previous?->getPositionMinor() ?? 0, $actor);
        $change = $entry->getChangeMinor();
        $this->postings->runAtomically(function () use ($entry, $change, $project, $asOf, $report): void {
            $this->entityManager->persist($entry);
            $this->entityManager->flush();
            if ($change !== 0) {
                $lines = $change > 0
                    ? [['role' => 'contract_wip', 'debit_minor' => $change, 'credit_minor' => 0, 'memo' => 'Earned ahead of certified'], ['role' => 'revenue', 'debit_minor' => 0, 'credit_minor' => $change, 'memo' => 'Revenue recognised over time']]
                    : [['role' => 'revenue', 'debit_minor' => -$change, 'credit_minor' => 0, 'memo' => 'Certified ahead of earned'], ['role' => 'contract_wip', 'debit_minor' => 0, 'credit_minor' => -$change, 'memo' => 'Contract WIP reduced']];
                $this->postings->post('construction_revenue_recognition', (int) $entry->getId(), $asOf, $report->currency, 'Revenue recognition '.$project->getTitle(), $lines);
            }
        });

        return $entry;
    }

    /** @param list<array{role: string, debit_minor: int, credit_minor: int, memo: string}> $lines */
    private function post(string $source, int $id, \DateTimeImmutable $date, string $currency, string $description, array $lines): void
    {
        try {
            $this->postings->post($source, $id, $date, $currency, $description, $lines);
        } catch (\DomainException $exception) {
            throw new ConstructionRefused($exception->getMessage());
        }
    }
}
