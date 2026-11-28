<?php

namespace App\Service\Estimating;

use App\Entity\CostResource;
use App\Entity\CostResourcePrice;
use App\Entity\Estimate;
use App\Entity\Tender;
use App\Service\Construction\ConstructionMoney;

/** API representation of estimating records: decimal-string amounts, quantities with three decimals, percent strings. */
final class EstimatingPresenter
{
    public function __construct(private readonly ConstructionMoney $money, private readonly EstimatingService $estimating)
    {
    }

    public function resource(CostResource $resource): array
    {
        return [
            'id' => $resource->getId(), 'code' => $resource->getCode(), 'name' => $resource->getName(), 'kind' => $resource->getKind(), 'unit' => $resource->getUnit(),
            'unit_price' => $this->money->format($resource->getUnitPriceMinor()), 'currency' => $resource->getCurrency(),
            'wastage_percent' => $this->money->formatPercent($resource->getWastageBp()), 'price_date' => $resource->getPriceDate()->format('Y-m-d'),
            'product_id' => $resource->getProduct()?->getId(), 'supplier_id' => $resource->getSupplier()?->getId(), 'supplier_name' => $resource->getSupplier()?->getName(),
            'active' => $resource->isActive(),
        ];
    }

    public function price(CostResourcePrice $price): array
    {
        return ['id' => $price->getId(), 'unit_price' => $this->money->format($price->getUnitPriceMinor()), 'wastage_percent' => $this->money->formatPercent($price->getWastageBp()), 'price_date' => $price->getPriceDate()->format('Y-m-d'), 'recorded_by' => $price->getRecordedBy()->getUserIdentifier(), 'recorded_at' => $price->getRecordedAt()->format(\DateTimeInterface::ATOM)];
    }

    public function summary(Estimate $estimate): array
    {
        return [
            'id' => $estimate->getId(), 'deal_id' => $estimate->getDeal()->getId(), 'deal_title' => $estimate->getDeal()->getTitle(), 'version' => $estimate->getVersion(),
            'title' => $estimate->getTitle(), 'currency' => $estimate->getCurrency(), 'status' => $estimate->getStatus(),
            'markups' => array_map($this->money->formatPercent(...), $estimate->getMarkups()),
            'based_on_id' => $estimate->getBasedOn()?->getId(), 'converted_to_project_id' => $estimate->getConvertedTo()?->getId(),
            'created_by' => $estimate->getCreatedBy()->getUserIdentifier(), 'updated_at' => $estimate->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    public function estimate(Estimate $estimate): array
    {
        $priced = $this->estimating->priced($estimate);
        $totals = $priced['totals'];
        $format = $this->money->format(...);

        return $this->summary($estimate) + [
            'sections' => array_map(fn (array $section): array => [
                'id' => $section['section']->getId(), 'code' => $section['section']->getCode(), 'title' => $section['section']->getTitle(),
                'own_markups' => $section['section']->getMarkups() !== null,
                'markups' => array_map($this->money->formatPercent(...), $section['markups']),
                'cost' => $format($section['cost']), 'overhead' => $format($section['overhead']), 'contingency' => $format($section['contingency']),
                'risk' => $format($section['risk']), 'profit' => $format($section['profit']), 'price' => $format($section['price']),
                'items' => array_map(fn (array $row): array => [
                    'id' => $row['item']->getId(), 'code' => $row['item']->getCode(), 'description' => $row['item']->getDescription(), 'unit' => $row['item']->getUnit(),
                    'quantity' => $this->estimating->formatQuantity($row['item']->getQuantityMilli()), 'cost_code' => $row['item']->getCostCodeLabel(),
                    'rate_mode' => $row['item']->getManualRateMinor() !== null ? 'manual' : 'build_up',
                    'unit_rate' => $format($row['unit_rate']), 'cost' => $format($row['cost']), 'price' => $format($row['price']),
                    'build_up' => array_map(fn (array $line): array => [
                        'resource_id' => $line['resource_id'], 'code' => $line['code'], 'name' => $line['name'], 'kind' => $line['kind'], 'unit' => $line['unit'],
                        'unit_price' => $format($line['unit_price_minor']), 'wastage_percent' => $this->money->formatPercent($line['wastage_bp']),
                        'quantity_per_unit' => $this->estimating->formatQuantity($line['quantity_per_unit_milli']),
                    ], $row['item']->getBuildUp()),
                ], $section['items']),
            ], $totals['sections']),
            'totals' => array_map($format, array_intersect_key($totals, array_flip(['cost', 'overhead', 'contingency', 'risk', 'profit', 'price']))),
        ];
    }

    public function tender(Tender $tender): array
    {
        return [
            'id' => $tender->getId(), 'deal_id' => $tender->getDeal()->getId(), 'deal_title' => $tender->getDeal()->getTitle(),
            'client_title' => $tender->getDeal()->getClient()->getTitle(), 'currency' => $tender->getCurrency(),
            'submission_deadline' => $tender->getSubmissionDeadline()->format('Y-m-d'),
            'bid_bond' => $this->money->format($tender->getBidBondMinor()), 'bid_bond_expiry' => $tender->getBidBondExpiry()?->format('Y-m-d'),
            'result' => $tender->getResult(), 'submitted_estimate_id' => $tender->getSubmittedEstimate()?->getId(),
            'submitted_price' => $tender->getSubmittedPriceMinor() !== null ? $this->money->format($tender->getSubmittedPriceMinor()) : null,
            'submitted_at' => $tender->getSubmittedAt()?->format(\DateTimeInterface::ATOM), 'result_reason' => $tender->getResultReason(),
            'winning_price' => $tender->getWinningPriceMinor() !== null ? $this->money->format($tender->getWinningPriceMinor()) : null,
        ];
    }
}
