<?php

namespace App\Service\Construction;

use App\Entity\Project;
use App\Entity\SubcontractAgreement;
use App\Entity\SubcontractClaim;
use App\Entity\Supplier;
use App\Entity\User;
use App\Repository\SubcontractAgreementRepository;
use App\Repository\SubcontractClaimRepository;
use App\Repository\SupplierRepository;
use App\Service\Module\ModuleGate;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Subcontract agreements and subcontractor claims. The agreement value is committed cost on its cost code; each
 * claim is cumulative, verified on site (site manager or project manager) and approved by a quantity surveyor who did
 * not verify it. Approved amounts are actual cost; retention is withheld on the cumulative approved amount.
 * Paying the subcontractor stays with Finance (payables).
 */
final class SubcontractService
{
    public function __construct(
        private readonly SubcontractAgreementRepository $agreements,
        private readonly SubcontractClaimRepository $claims,
        private readonly SupplierRepository $suppliers,
        private readonly ContractService $contracts,
        private readonly ConstructionMoney $money,
        private readonly SiteAccess $siteAccess,
        private readonly SubcontractCompliance $compliance,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @param array<string, mixed> $input */
    public function create(Project $project, array $input, User $actor): SubcontractAgreement
    {
        $contract = $this->contracts->contractFor($project);
        $supplier = isset($input['supplier_id']) && is_int($input['supplier_id']) ? $this->suppliers->find($input['supplier_id']) : null;
        if (!$supplier instanceof Supplier) {
            throw ConstructionRefused::invalid('Choose an existing supplier as the subcontractor.');
        }
        if (!isset($input['cost_code_id']) || !is_int($input['cost_code_id'])) {
            throw ConstructionRefused::invalid('Choose the cost code the subcontract is charged to.');
        }
        $costCode = $this->contracts->costCodeOf($project, $input['cost_code_id']);
        $value = $this->contracts->amount($input['value'] ?? null, 'Subcontract value');
        $retentionBp = isset($input['retention_percent'])
            ? ($this->money->parsePercent((string) $input['retention_percent'], 2_000) ?? throw ConstructionRefused::invalid('Retention must be a percentage from 0 to 20 with at most two decimals.'))
            : 100 * (int) $this->modules->setting('construction', 'default_retention_percent');
        $agreement = ConstructionRefused::guard(fn (): SubcontractAgreement => new SubcontractAgreement(
            $project,
            $this->agreements->nextNumber($project),
            $supplier,
            $costCode,
            (string) ($input['title'] ?? ''),
            (string) ($input['scope'] ?? ''),
            $value,
            $contract->getCurrency(),
            $retentionBp,
            $actor,
        ));
        ConstructionRefused::guard(fn (): SubcontractAgreement => $agreement->requireDocuments($this->documentKinds($input['required_documents'] ?? ['insurance'])));
        $this->applyTerms($agreement, $input);
        $this->entityManager->persist($agreement);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another subcontract was numbered at the same time; please try again.');
        }
        $this->auditLogger->info('Subcontract created.', ['subcontract_id' => $agreement->getId(), 'project_id' => $project->getId(), 'value_minor' => $value, 'actor' => $actor->getUserIdentifier()]);

        return $agreement;
    }

    /** @param array<string, mixed> $input title, scope, value, status=closed */
    public function update(SubcontractAgreement $agreement, array $input, User $actor): SubcontractAgreement
    {
        $before = $agreement->getValueMinor();
        if (array_key_exists('title', $input) || array_key_exists('scope', $input)) {
            ConstructionRefused::guard(static fn (): SubcontractAgreement => $agreement->describe((string) ($input['title'] ?? $agreement->getTitle()), (string) ($input['scope'] ?? $agreement->getScope())));
        }
        if (isset($input['value'])) {
            $value = $this->contracts->amount($input['value'], 'Subcontract value');
            ConstructionRefused::guard(fn (): SubcontractAgreement => $agreement->revalue($value, $this->approvedToDate($agreement)));
        }
        if (array_key_exists('required_documents', $input)) {
            ConstructionRefused::guard(fn (): SubcontractAgreement => $agreement->requireDocuments($this->documentKinds($input['required_documents'])));
        }
        $this->applyTerms($agreement, $input);
        if (($input['status'] ?? null) === 'closed') {
            if ($this->claims->findOpen($agreement) !== null) {
                throw new ConstructionRefused('Decide the open claim before closing the subcontract.');
            }
            ConstructionRefused::guard(static fn (): SubcontractAgreement => $agreement->close());
        } elseif (isset($input['status']) && $input['status'] !== $agreement->getStatus()) {
            throw ConstructionRefused::invalid('A subcontract can only be closed.');
        }
        $this->entityManager->flush();
        if ($before !== $agreement->getValueMinor() || $agreement->getStatus() === 'closed') {
            $this->auditLogger->info('Subcontract changed.', ['subcontract_id' => $agreement->getId(), 'value_before_minor' => $before, 'value_minor' => $agreement->getValueMinor(), 'status' => $agreement->getStatus(), 'actor' => $actor->getUserIdentifier()]);
        }

        return $agreement;
    }

    /** @param array<string, mixed> $input period_end, claimed_cumulative, supplier_reference */
    public function recordClaim(SubcontractAgreement $agreement, array $input, User $actor): SubcontractClaim
    {
        if ($this->claims->findOpen($agreement) !== null) {
            throw new ConstructionRefused('This subcontract already has an open claim.');
        }
        $previous = $this->claims->latestApproved($agreement);
        $periodEnd = $this->contracts->date($input['period_end'] ?? null, 'Period end');
        if ($previous !== null && $periodEnd <= $previous->getPeriodEnd()) {
            throw ConstructionRefused::invalid(sprintf('The period must end after the last approved claim (%s).', $previous->getPeriodEnd()->format('Y-m-d')));
        }
        $reference = isset($input['supplier_reference']) && is_string($input['supplier_reference']) && trim($input['supplier_reference']) !== '' ? trim($input['supplier_reference']) : null;
        if ($reference !== null && mb_strlen($reference) > 80) {
            throw ConstructionRefused::invalid('Supplier reference is limited to 80 characters.');
        }
        $claimed = $this->contracts->amount($input['claimed_cumulative'] ?? null, 'Claimed to date');
        $claim = ConstructionRefused::guard(fn (): SubcontractClaim => new SubcontractClaim(
            $agreement,
            $this->claims->nextNumber($agreement),
            $periodEnd,
            $claimed,
            $previous?->getApprovedMinor() ?? 0,
            $previous?->getRetentionMinor() ?? 0,
            $reference,
            $actor,
        ));
        $this->entityManager->persist($claim);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another claim was numbered at the same time; please try again.');
        }

        return $claim;
    }

    public function verify(SubcontractClaim $claim, mixed $amount, ?string $comment, User $actor): SubcontractClaim
    {
        $this->requireSiteAccess($claim, $actor);
        $verified = $amount === null ? $claim->getClaimedMinor() : $this->contracts->amount($amount, 'Verified to date');
        ConstructionRefused::guard(static fn (): SubcontractClaim => $claim->verify($verified, $actor, $comment));
        $this->entityManager->flush();

        return $claim;
    }

    /**
     * Approves a verified claim. Missing or expired compliance documents block approval unless an administrator
     * gives an override reason, which is kept on the claim and also lets it be billed.
     */
    public function approve(SubcontractClaim $claim, mixed $amount, ?string $comment, User $actor, ?string $override = null, bool $mayOverride = false, ?\DateTimeImmutable $today = null): SubcontractClaim
    {
        $gaps = $this->compliance->gaps($claim->getAgreement(), $today ?? new \DateTimeImmutable('today'));
        if ($gaps !== []) {
            if ($override === null || trim($override) === '') {
                throw new ConstructionRefused(sprintf('Compliance documents missing or expired: %s. Record them, or have an administrator approve with an override reason.', implode(', ', $gaps)));
            }
            if (!$mayOverride) {
                throw ConstructionRefused::forbidden('Only an administrator can override missing compliance documents.');
            }
            ConstructionRefused::guard(static fn (): SubcontractClaim => $claim->overrideCompliance($override, $actor));
        }
        $approved = $amount === null ? (int) $claim->getVerifiedMinor() : $this->contracts->amount($amount, 'Approved to date');
        $retention = $this->money->share($approved, $claim->getAgreement()->getRetentionBp());
        ConstructionRefused::guard(static fn (): SubcontractClaim => $claim->approve($approved, $retention, $actor, $comment));
        $this->entityManager->flush();
        $this->auditLogger->info('Subcontractor claim approved.', ['claim_id' => $claim->getId(), 'subcontract_id' => $claim->getAgreement()->getId(), 'approved_minor' => $approved, 'net_payable_minor' => $claim->getNetPayableMinor(), 'actor' => $actor->getUserIdentifier()]);

        return $claim;
    }

    /** Quantity surveyors may reject any open claim; site managers a claim they have not passed on yet. */
    public function reject(SubcontractClaim $claim, ?string $reason, User $actor): SubcontractClaim
    {
        if (!$this->siteAccess->isQuantitySurveyor($actor)) {
            $this->requireSiteAccess($claim, $actor);
            if ($claim->getStatus() !== 'submitted') {
                throw ConstructionRefused::forbidden('Only a quantity surveyor can reject a verified claim.');
            }
        }
        ConstructionRefused::guard(static fn (): SubcontractClaim => $claim->reject($actor, (string) $reason));
        $this->entityManager->flush();

        return $claim;
    }

    /**
     * Payment terms, start and end dates, and the split over cost codes; each key present replaces what is there.
     *
     * @param array<string, mixed> $input payment_terms_days, start_date, end_date, cost_split [{cost_code_id, value}] ([] for a single cost code)
     */
    private function applyTerms(SubcontractAgreement $agreement, array $input): void
    {
        if (array_key_exists('payment_terms_days', $input) || array_key_exists('start_date', $input) || array_key_exists('end_date', $input)) {
            $days = array_key_exists('payment_terms_days', $input) ? $input['payment_terms_days'] : $agreement->getPaymentTermsDays();
            if ($days !== null && !is_int($days)) {
                throw ConstructionRefused::invalid('Payment terms are a whole number of days.');
            }
            $start = array_key_exists('start_date', $input) ? $this->contracts->optionalDate($input['start_date'], 'Start date') : $agreement->getStartDate();
            $end = array_key_exists('end_date', $input) ? $this->contracts->optionalDate($input['end_date'], 'End date') : $agreement->getEndDate();
            ConstructionRefused::guard(static fn (): SubcontractAgreement => $agreement->setTerms($days, $start, $end));
        }
        if (isset($input['cost_split'])) {
            if (!is_array($input['cost_split'])) {
                throw ConstructionRefused::invalid('The cost split is a list of cost codes with values.');
            }
            $lines = [];
            foreach ($input['cost_split'] as $line) {
                if (!is_array($line) || !is_int($line['cost_code_id'] ?? null)) {
                    throw ConstructionRefused::invalid('Each split line needs a cost_code_id and a value.');
                }
                $lines[] = ['cost_code' => $this->contracts->costCodeOf($agreement->getProject(), $line['cost_code_id']), 'value_minor' => $this->contracts->amount($line['value'] ?? null, 'Split value')];
            }
            ConstructionRefused::guard(static fn (): SubcontractAgreement => $agreement->split($lines));
        }
    }

    /** @return list<string> */
    private function documentKinds(mixed $kinds): array
    {
        if (!is_array($kinds) || array_filter($kinds, static fn (mixed $kind): bool => !is_string($kind)) !== []) {
            throw ConstructionRefused::invalid('Required documents must be a list of document kinds.');
        }

        return array_values($kinds);
    }

    public function approvedToDate(SubcontractAgreement $agreement): int
    {
        return $this->claims->latestApproved($agreement)?->getApprovedMinor() ?? 0;
    }

    private function requireSiteAccess(SubcontractClaim $claim, User $actor): void
    {
        if (!$this->siteAccess->canManageSite($actor, $claim->getAgreement()->getProject())) {
            throw ConstructionRefused::forbidden('Only a site manager or the project manager can verify claims on this project.');
        }
    }
}
