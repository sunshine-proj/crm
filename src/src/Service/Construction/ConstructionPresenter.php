<?php

namespace App\Service\Construction;

use App\Entity\ChangeOrder;
use App\Entity\ConstructionContract;
use App\Entity\ContractItem;
use App\Entity\CostCode;
use App\Entity\PaymentApplication;
use App\Entity\RetentionRelease;
use App\Entity\SiteDiaryEntry;
use App\Entity\SubcontractAgreement;
use App\Entity\SubcontractClaim;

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
            'claimed_to_date' => $this->money->format($application->getClaimedMinor()),
            'previous_certified' => $this->money->format($application->getPreviousCertifiedMinor()),
            'previous_retention' => $this->money->format($application->getPreviousRetentionMinor()),
            'certified_to_date' => $certified ? $this->money->format((int) $application->getCertifiedMinor()) : null,
            'retention_to_date' => $certified ? $this->money->format((int) $application->getRetentionMinor()) : null,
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

    /** @param list<SubcontractClaim>|null $claims */
    public function agreement(SubcontractAgreement $agreement, int $approvedToDate, ?array $claims = null): array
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
            'created_by' => $agreement->getCreatedBy()->getUserIdentifier(),
            'created_at' => $agreement->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
        if ($claims !== null) {
            $serialized['claims'] = array_map($this->claim(...), $claims);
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
