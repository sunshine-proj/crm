<?php

namespace App\Service\Construction;

use App\Entity\BudgetTransfer;
use App\Entity\ChangeOrder;
use App\Entity\ConstructionContract;
use App\Entity\ContractItem;
use App\Entity\CostCode;
use App\Entity\CostForecastEntry;
use App\Entity\CrewTimesheet;
use App\Entity\PunchItem;
use App\Entity\Rfi;
use App\Entity\PaymentApplication;
use App\Entity\RetentionRelease;
use App\Entity\SiteDiaryEntry;
use App\Entity\SubcontractAgreement;
use App\Entity\SubcontractClaim;
use App\Entity\SubcontractorDocument;

/** API representation of construction records: snake_case keys, decimal-string amounts, ISO 8601 timestamps. */
final class ConstructionPresenter
{
    public function __construct(private readonly ConstructionMoney $money)
    {
    }

    /** @param list<ContractItem> $items */
    public function contract(ConstructionContract $contract, array $items): array
    {
        $original = 0;
        $variations = 0;
        foreach ($items as $item) {
            if ($item->isVariation()) {
                $variations += $item->getAmountMinor();
            } else {
                $original += $item->getAmountMinor();
            }
        }

        return [
            'id' => $contract->getId(),
            'project_id' => $contract->getProject()->getId(),
            'currency' => $contract->getCurrency(),
            'retention_percent' => $this->money->formatPercent($contract->getRetentionBp()),
            'tax_code' => $contract->getTaxCode(),
            'client_reference' => $contract->getClientReference(),
            'practical_completion_date' => $contract->getPracticalCompletionDate()?->format('Y-m-d'),
            'defects_liability_end_date' => $contract->getDefectsLiabilityEndDate()?->format('Y-m-d'),
            'billing_started' => $contract->isBillingStarted(),
            'advance_amount' => $this->money->format($contract->getAdvanceMinor()),
            'advance_recovery_percent' => $this->money->formatPercent($contract->getAdvanceRecoveryBp()),
            'advance_invoice_id' => $contract->getAdvanceInvoice()?->getId(),
            'advance_invoice_number' => $contract->getAdvanceInvoice()?->getInvoiceNumber(),
            'original_value' => $this->money->format($original),
            'approved_variations' => $this->money->format($variations),
            'contract_value' => $this->money->format($original + $variations),
            'items' => array_map($this->item(...), $items),
            'updated_at' => $contract->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function item(ContractItem $item): array
    {
        return [
            'id' => $item->getId(),
            'code' => $item->getCode(),
            'description' => $item->getDescription(),
            'amount' => $this->money->format($item->getAmountMinor()),
            'unit' => $item->getUnit(),
            'quantity' => $item->getQuantityMilli() !== null ? $this->money->formatQuantity($item->getQuantityMilli()) : null,
            'rate' => $item->getRateMinor() !== null ? $this->money->format($item->getRateMinor()) : null,
            'cost_code_id' => $item->getCostCode()?->getId(),
            'change_order_id' => $item->getChangeOrder()?->getId(),
            'is_variation' => $item->isVariation(),
        ];
    }

    public function costCode(CostCode $costCode): array
    {
        return [
            'id' => $costCode->getId(),
            'project_id' => $costCode->getProject()->getId(),
            'code' => $costCode->getCode(),
            'name' => $costCode->getName(),
            'budget' => $this->money->format($costCode->getBudgetMinor()),
            'forecast_to_complete' => $costCode->getForecastToCompleteMinor() !== null ? $this->money->format($costCode->getForecastToCompleteMinor()) : null,
            'forecast_updated_by' => $costCode->getForecastUpdatedBy()?->getUserIdentifier(),
            'forecast_updated_at' => $costCode->getForecastUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    public function changeOrder(ChangeOrder $changeOrder): array
    {
        return [
            'id' => $changeOrder->getId(),
            'project_id' => $changeOrder->getProject()->getId(),
            'number' => $changeOrder->getNumber(),
            'reference' => $changeOrder->getReference(),
            'title' => $changeOrder->getTitle(),
            'description' => $changeOrder->getDescription(),
            'origin' => $changeOrder->getOrigin(),
            'status' => $changeOrder->getStatus(),
            'revenue' => $this->money->format($changeOrder->getRevenueMinor()),
            'cost_lines' => array_map(fn (array $line): array => ['cost_code_id' => $line['cost_code_id'], 'amount' => $this->money->format($line['amount_minor'])], $changeOrder->getCostLines()),
            'cost_total' => $this->money->format($changeOrder->getCostTotalMinor()),
            'time_impact_days' => $changeOrder->getTimeImpactDays(),
            'priced_lines' => array_map(fn (array $line): array => ['description' => $line['description'], 'unit' => $line['unit'], 'quantity' => $this->money->formatQuantity($line['quantity_milli']), 'rate' => $this->money->format($line['rate_minor']), 'amount' => $this->money->format($line['amount_minor'])], $changeOrder->getPricedLines()),
            'signed_copy' => $changeOrder->getSignedCopy() === null ? null : ['file_name' => $changeOrder->getSignedCopy()->getOriginalName(), 'sha256' => $changeOrder->getSignedCopy()->getSha256(), 'uploaded_by' => $changeOrder->getSignedCopy()->getUploadedBy()->getUserIdentifier(), 'uploaded_at' => $changeOrder->getSignedCopy()->getCreatedAt()->format(\DateTimeInterface::ATOM)],
            'client_reference' => $changeOrder->getClientReference(),
            'author_email' => $changeOrder->getAuthor()->getUserIdentifier(),
            'submitted_at' => $changeOrder->getSubmittedAt()?->format(\DateTimeInterface::ATOM),
            'decided_by' => $changeOrder->getDecidedBy()?->getUserIdentifier(),
            'decided_at' => $changeOrder->getDecidedAt()?->format(\DateTimeInterface::ATOM),
            'decision_comment' => $changeOrder->getDecisionComment(),
            'created_at' => $changeOrder->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function application(PaymentApplication $application): array
    {
        $certified = $application->isCertified();
        $netDue = $application->getNetDueMinor();

        return [
            'id' => $application->getId(),
            'project_id' => $application->getProject()->getId(),
            'number' => $application->getNumber(),
            'reference' => $application->getReference(),
            'period_end' => $application->getPeriodEnd()->format('Y-m-d'),
            'status' => $application->getStatus(),
            'currency' => $application->getCurrency(),
            'retention_percent' => $this->money->formatPercent($application->getRetentionBp()),
            'lines' => array_map(fn (array $line): array => [
                'item_id' => $line['item_id'],
                'code' => $line['code'],
                'description' => $line['description'],
                'item_amount' => $this->money->format($line['item_amount_minor']),
                'previous_certified' => $this->money->format($line['previous_certified_minor']),
                'claimed_cumulative' => $this->money->format($line['claimed_cumulative_minor']),
                'claimed_this_period' => $this->money->format($line['claimed_cumulative_minor'] - $line['previous_certified_minor']),
                'certified_cumulative' => $line['certified_cumulative_minor'] !== null ? $this->money->format($line['certified_cumulative_minor']) : null,
            ], $application->getLines()),
            'materials_on_site_claimed' => $this->money->format($application->getMaterialsClaimedMinor()),
            'materials_on_site_certified' => $application->getMaterialsCertifiedMinor() !== null ? $this->money->format($application->getMaterialsCertifiedMinor()) : null,
            'claimed_to_date' => $this->money->format($application->getClaimedMinor()),
            'previous_certified' => $this->money->format($application->getPreviousCertifiedMinor()),
            'previous_retention' => $this->money->format($application->getPreviousRetentionMinor()),
            'certified_to_date' => $certified ? $this->money->format((int) $application->getCertifiedMinor()) : null,
            'retention_to_date' => $certified ? $this->money->format((int) $application->getRetentionMinor()) : null,
            'previous_advance_recovered' => $this->money->format($application->getPreviousAdvanceRecoveredMinor()),
            'advance_recovered_to_date' => $application->getAdvanceRecoveredMinor() !== null ? $this->money->format($application->getAdvanceRecoveredMinor()) : null,
            'net_due' => $netDue !== null ? $this->money->format($netDue) : null,
            'certificate_reference' => $application->getCertificateReference(),
            'certifier_name' => $application->getCertifierName(),
            'certified_on' => $application->getCertifiedOn()?->format('Y-m-d'),
            'certification_recorded_by' => $application->getCertificationRecordedBy()?->getUserIdentifier(),
            'invoice_id' => $application->getInvoice()?->getId(),
            'invoice_number' => $application->getInvoice()?->getInvoiceNumber(),
            'can_invoice' => $application->awaitsInvoice(),
            'created_by' => $application->getCreatedBy()->getUserIdentifier(),
            'submitted_at' => $application->getSubmittedAt()?->format(\DateTimeInterface::ATOM),
            'created_at' => $application->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @param array{held: int, withheld: int, released: int, releases: list<RetentionRelease>} $retention */
    public function retention(ConstructionContract $contract, array $retention): array
    {
        return [
            'project_id' => $contract->getProject()->getId(),
            'currency' => $contract->getCurrency(),
            'retention_percent' => $this->money->formatPercent($contract->getRetentionBp()),
            'withheld_to_date' => $this->money->format($retention['withheld']),
            'released' => $this->money->format($retention['released']),
            'held' => $this->money->format($retention['held']),
            'can_release' => $contract->getPracticalCompletionDate() !== null && $retention['held'] > 0,
            'practical_completion_date' => $contract->getPracticalCompletionDate()?->format('Y-m-d'),
            'defects_liability_end_date' => $contract->getDefectsLiabilityEndDate()?->format('Y-m-d'),
            'releases' => array_map($this->release(...), $retention['releases']),
        ];
    }

    public function release(RetentionRelease $release): array
    {
        return [
            'id' => $release->getId(),
            'amount' => $this->money->format($release->getAmountMinor()),
            'currency' => $release->getCurrency(),
            'reason' => $release->getReason(),
            'invoice_id' => $release->getInvoice()->getId(),
            'invoice_number' => $release->getInvoice()->getInvoiceNumber(),
            'invoice_status' => $release->getInvoice()->getStatus(),
            'created_by' => $release->getCreatedBy()->getUserIdentifier(),
            'created_at' => $release->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function rfi(Rfi $rfi, bool $canWrite, \DateTimeImmutable $today): array
    {
        return [
            'id' => $rfi->getId(),
            'project_id' => $rfi->getProject()->getId(),
            'reference' => $rfi->getReference(),
            'subject' => $rfi->getSubject(),
            'question' => $rfi->getQuestion(),
            'addressed_to' => $rfi->getAddressedTo(),
            'drawing_id' => $rfi->getDrawing()?->getId(),
            'drawing_number' => $rfi->getDrawing()?->getNumber(),
            'due_date' => $rfi->getDueDate()->format('Y-m-d'),
            'overdue' => $rfi->isOverdueOn($today),
            'status' => $rfi->getStatus(),
            'answer' => $rfi->getAnswer(),
            'answered_by' => $rfi->getAnsweredBy(),
            'answered_on' => $rfi->getAnsweredOn()?->format('Y-m-d'),
            'raised_by' => $rfi->getRaisedBy()->getUserIdentifier(),
            'closed_by' => $rfi->getClosedBy()?->getUserIdentifier(),
            'closed_at' => $rfi->getClosedAt()?->format(\DateTimeInterface::ATOM),
            'created_at' => $rfi->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'can_edit' => $canWrite,
        ];
    }

    public function punchItem(PunchItem $item, bool $canWrite, \DateTimeImmutable $today): array
    {
        return [
            'id' => $item->getId(),
            'project_id' => $item->getProject()->getId(),
            'reference' => $item->getReference(),
            'title' => $item->getTitle(),
            'description' => $item->getDescription(),
            'location' => $item->getLocation(),
            'supplier_id' => $item->getResponsible()?->getId(),
            'responsible' => $item->getResponsible()?->getName() ?? 'Own team',
            'due_date' => $item->getDueDate()?->format('Y-m-d'),
            'overdue' => $item->isOverdueOn($today),
            'drawing_id' => $item->getDrawing()?->getId(),
            'drawing_number' => $item->getDrawing()?->getNumber(),
            'pin_x' => $item->getPinXBp() !== null ? number_format($item->getPinXBp() / 100, 2, '.', '') : null,
            'pin_y' => $item->getPinYBp() !== null ? number_format($item->getPinYBp() / 100, 2, '.', '') : null,
            'status' => $item->getStatus(),
            'defects_period' => $item->isDefectsPeriod(),
            'evidence' => $item->getEvidence(),
            'raised_by' => $item->getRaisedBy()->getUserIdentifier(),
            'closed_by' => $item->getClosedBy()?->getUserIdentifier(),
            'closed_at' => $item->getClosedAt()?->format(\DateTimeInterface::ATOM),
            'created_at' => $item->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'can_edit' => $canWrite,
        ];
    }

    public function crewSheet(CrewTimesheet $sheet): array
    {
        return [
            'id' => $sheet->getId(),
            'project_id' => $sheet->getProject()->getId(),
            'work_date' => $sheet->getWorkDate()->format('Y-m-d'),
            'description' => $sheet->getDescription(),
            'rows' => $sheet->getRows(),
            'total_minutes' => $sheet->getTotalMinutes(),
            'recorded_by' => $sheet->getRecordedBy()->getUserIdentifier(),
            'created_at' => $sheet->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function forecastEntry(CostForecastEntry $entry): array
    {
        $format = fn (?int $minor): ?string => $minor !== null ? $this->money->format($minor) : null;

        return [
            'id' => $entry->getId(),
            'previous' => $format($entry->getPreviousMinor()),
            'forecast_to_complete' => $format($entry->getToCompleteMinor()),
            'recorded_by' => $entry->getRecordedBy()->getUserIdentifier(),
            'recorded_at' => $entry->getRecordedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function transfer(BudgetTransfer $transfer): array
    {
        return [
            'id' => $transfer->getId(),
            'project_id' => $transfer->getProject()->getId(),
            'from_cost_code_id' => $transfer->getFromCostCode()->getId(),
            'from_cost_code' => $transfer->getFromCostCode()->getCode(),
            'to_cost_code_id' => $transfer->getToCostCode()->getId(),
            'to_cost_code' => $transfer->getToCostCode()->getCode(),
            'amount' => $this->money->format($transfer->getAmountMinor()),
            'reason' => $transfer->getReason(),
            'status' => $transfer->getStatus(),
            'requested_by' => $transfer->getRequestedBy()->getUserIdentifier(),
            'decided_by' => $transfer->getDecidedBy()?->getUserIdentifier(),
            'decided_at' => $transfer->getDecidedAt()?->format(\DateTimeInterface::ATOM),
            'decision_comment' => $transfer->getDecisionComment(),
            'created_at' => $transfer->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function variation(\App\Entity\SubcontractVariation $variation): array
    {
        return [
            'id' => $variation->getId(),
            'subcontract_id' => $variation->getAgreement()->getId(),
            'reference' => $variation->getReference(),
            'description' => $variation->getDescription(),
            'amount' => $this->money->format($variation->getAmountMinor()),
            'status' => $variation->getStatus(),
            'proposed_by' => $variation->getProposedBy()->getUserIdentifier(),
            'decided_by' => $variation->getDecidedBy()?->getUserIdentifier(),
            'decided_at' => $variation->getDecidedAt()?->format(\DateTimeInterface::ATOM),
            'decision_comment' => $variation->getDecisionComment(),
            'created_at' => $variation->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function backCharge(\App\Entity\BackCharge $charge): array
    {
        return [
            'id' => $charge->getId(),
            'subcontract_id' => $charge->getAgreement()->getId(),
            'description' => $charge->getDescription(),
            'amount' => $this->money->format($charge->getAmountMinor()),
            'charged_on' => $charge->getChargedOn()->format('Y-m-d'),
            'status' => $charge->getStatus(),
            'deducted_from_bill_id' => $charge->getDeductedFrom()?->getId(),
            'recorded_by' => $charge->getRecordedBy()->getUserIdentifier(),
        ];
    }

    public function rating(\App\Entity\SubcontractorRating $rating): array
    {
        return [
            'id' => $rating->getId(),
            'subcontract_id' => $rating->getAgreement()->getId(),
            'subcontract_reference' => $rating->getAgreement()->getReference(),
            'project_title' => $rating->getAgreement()->getProject()->getTitle(),
            'scores' => $rating->getScores(),
            'comment' => $rating->getComment(),
            'rated_by' => $rating->getRatedBy()->getUserIdentifier(),
            'updated_at' => $rating->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function document(SubcontractorDocument $document, \DateTimeImmutable $today): array
    {
        return [
            'id' => $document->getId(),
            'supplier_id' => $document->getSupplier()->getId(),
            'kind' => $document->getKind(),
            'reference' => $document->getReference(),
            'valid_until' => $document->getValidUntil()->format('Y-m-d'),
            'valid' => $document->isValidOn($today),
            'review_status' => $document->getReviewStatus(),
            'file_name' => $document->getFileName(),
            'reviewed_by' => $document->getReviewedBy()?->getUserIdentifier(),
            'review_note' => $document->getReviewNote(),
            'recorded_by' => $document->getRecordedBy()->getUserIdentifier(),
            'created_at' => $document->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param list<SubcontractClaim>|null $claims
     * @param list<array{kind: string, document: SubcontractorDocument|null, valid: bool}>|null $compliance
     */
    public function agreement(SubcontractAgreement $agreement, int $approvedToDate, ?array $claims = null, ?array $compliance = null): array
    {
        $serialized = [
            'id' => $agreement->getId(),
            'project_id' => $agreement->getProject()->getId(),
            'number' => $agreement->getNumber(),
            'reference' => $agreement->getReference(),
            'supplier_id' => $agreement->getSupplier()->getId(),
            'supplier_name' => $agreement->getSupplier()->getName(),
            'cost_code_id' => $agreement->getCostCode()->getId(),
            'cost_code' => $agreement->getCostCode()->getCode(),
            'title' => $agreement->getTitle(),
            'scope' => $agreement->getScope(),
            'value' => $this->money->format($agreement->getValueMinor()),
            'currency' => $agreement->getCurrency(),
            'retention_percent' => $this->money->formatPercent($agreement->getRetentionBp()),
            'approved_to_date' => $this->money->format($approvedToDate),
            'remaining' => $this->money->format($agreement->isActive() ? $agreement->getValueMinor() - $approvedToDate : 0),
            'status' => $agreement->getStatus(),
            'required_documents' => $agreement->getRequiredDocuments(),
            'payment_terms_days' => $agreement->getPaymentTermsDays(),
            'start_date' => $agreement->getStartDate()?->format('Y-m-d'),
            'end_date' => $agreement->getEndDate()?->format('Y-m-d'),
            'cost_split' => array_map(fn (array $line): array => ['cost_code_id' => $line['cost_code_id'], 'value' => $this->money->format($line['value_minor'])], $agreement->getCostSplit()),
            'created_by' => $agreement->getCreatedBy()->getUserIdentifier(),
            'created_at' => $agreement->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
        if ($claims !== null) {
            $serialized['claims'] = array_map($this->claim(...), $claims);
        }
        if ($compliance !== null) {
            $serialized['compliance'] = array_map(static fn (array $row): array => [
                'kind' => $row['kind'],
                'reference' => $row['document']?->getReference(),
                'valid_until' => $row['document']?->getValidUntil()->format('Y-m-d'),
                'review_status' => $row['document']?->getReviewStatus(),
                'valid' => $row['valid'],
            ], $compliance);
            $serialized['compliant'] = array_filter($compliance, static fn (array $row): bool => !$row['valid']) === [];
        }

        return $serialized;
    }

    public function claim(SubcontractClaim $claim): array
    {
        $agreement = $claim->getAgreement();
        $optional = fn (?int $minor): ?string => $minor !== null ? $this->money->format($minor) : null;

        return [
            'id' => $claim->getId(),
            'subcontract_id' => $agreement->getId(),
            'subcontract_reference' => $agreement->getReference(),
            'subcontract_title' => $agreement->getTitle(),
            'supplier_name' => $agreement->getSupplier()->getName(),
            'project_id' => $agreement->getProject()->getId(),
            'project_title' => $agreement->getProject()->getTitle(),
            'number' => $claim->getNumber(),
            'period_end' => $claim->getPeriodEnd()->format('Y-m-d'),
            'supplier_reference' => $claim->getSupplierReference(),
            'status' => $claim->getStatus(),
            'currency' => $agreement->getCurrency(),
            'claimed_to_date' => $this->money->format($claim->getClaimedMinor()),
            'previous_approved' => $this->money->format($claim->getPreviousApprovedMinor()),
            'claimed_this_period' => $this->money->format($claim->getClaimedMinor() - $claim->getPreviousApprovedMinor()),
            'verified_to_date' => $optional($claim->getVerifiedMinor()),
            'approved_to_date' => $optional($claim->getApprovedMinor()),
            'retention_to_date' => $optional($claim->getRetentionMinor()),
            'net_payable' => $optional($claim->getNetPayableMinor()),
            'recorded_by' => $claim->getRecordedBy()->getUserIdentifier(),
            'verified_by' => $claim->getVerifiedBy()?->getUserIdentifier(),
            'verified_at' => $claim->getVerifiedAt()?->format(\DateTimeInterface::ATOM),
            'decided_by' => $claim->getDecidedBy()?->getUserIdentifier(),
            'decided_at' => $claim->getDecidedAt()?->format(\DateTimeInterface::ATOM),
            'comment' => $claim->getComment(),
            'compliance_override' => $claim->getComplianceOverride(),
            'compliance_override_by' => $claim->getComplianceOverrideBy()?->getUserIdentifier(),
            'payable_bill_id' => $claim->getPayableBill()?->getId(),
            'can_bill' => $claim->awaitsPayable(),
            'created_at' => $claim->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function diaryEntry(SiteDiaryEntry $entry, bool $canWrite): array
    {
        $serialized = [
            'id' => $entry->getId(),
            'project_id' => $entry->getProject()->getId(),
            'entry_date' => $entry->getEntryDate()->format('Y-m-d'),
            'weather' => $entry->getWeather(),
            'workforce' => $entry->getWorkforce(),
            'headcount' => $entry->getHeadcount(),
        ];
        foreach (SiteDiaryEntry::TEXT_FIELDS as $name) {
            $serialized[$name] = $entry->getSection($name);
        }

        return $serialized + [
            'author_email' => $entry->getAuthor()->getUserIdentifier(),
            'signed_off_by' => $entry->getSignedOffBy()?->getUserIdentifier(),
            'signed_off_at' => $entry->getSignedOffAt()?->format(\DateTimeInterface::ATOM),
            'can_edit' => $canWrite && !$entry->isSignedOff(),
            'updated_at' => $entry->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
