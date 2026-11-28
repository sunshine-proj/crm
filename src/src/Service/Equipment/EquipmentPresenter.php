<?php

namespace App\Service\Equipment;

use App\Entity\Equipment;
use App\Entity\EquipmentCost;
use App\Entity\EquipmentUsage;
use App\Service\Construction\ConstructionMoney;

final class EquipmentPresenter
{
    public function __construct(private readonly ConstructionMoney $money)
    {
    }

    public function equipment(Equipment $equipment, \DateTimeImmutable $today): array
    {
        $date = static fn (?\DateTimeImmutable $value): ?string => $value?->format('Y-m-d');

        return [
            'id' => $equipment->getId(), 'code' => $equipment->getCode(), 'name' => $equipment->getName(), 'category' => $equipment->getCategory(),
            'serial_number' => $equipment->getSerialNumber(), 'ownership' => $equipment->getOwnership(), 'status' => $equipment->status(),
            'currency' => $equipment->getCurrency(), 'charge_rate' => $this->money->format($equipment->getChargeRateMinor()),
            'hire_supplier_id' => $equipment->getHireSupplier()?->getId(), 'hire_supplier_name' => $equipment->getHireSupplier()?->getName(),
            'hire_rate' => $equipment->getHireRateMinor() !== null ? $this->money->format($equipment->getHireRateMinor()) : null,
            'on_hire_date' => $date($equipment->getOnHireDate()), 'planned_off_hire_date' => $date($equipment->getPlannedOffHireDate()), 'off_hired_on' => $date($equipment->getOffHiredOn()),
            'hire_overrun' => $equipment->isOnHire() && $equipment->getPlannedOffHireDate() !== null && $equipment->getPlannedOffHireDate() < $today,
            'project_id' => $equipment->getCurrentProject()?->getId(), 'project_title' => $equipment->getCurrentProject()?->getTitle(),
            'meter_hours' => intdiv($equipment->getMeterTenths(), 10).'.'.($equipment->getMeterTenths() % 10),
            'next_service_date' => $date($equipment->getNextServiceDate()), 'service_due' => $equipment->getNextServiceDate() !== null && $equipment->getNextServiceDate() <= $today,
            'inspection_valid_until' => $date($equipment->getInspectionValidUntil()), 'inspection_expired' => $equipment->getInspectionValidUntil() !== null && $equipment->getInspectionValidUntil() < $today,
            'responsible_email' => $equipment->getResponsible()?->getUserIdentifier(), 'responsible_id' => $equipment->getResponsible()?->getId(),
        ];
    }

    public function usage(EquipmentUsage $usage): array
    {
        return [
            'id' => $usage->getId(), 'equipment_id' => $usage->getEquipment()->getId(), 'equipment_code' => $usage->getEquipment()->getCode(),
            'project_id' => $usage->getProject()->getId(), 'project_title' => $usage->getProject()->getTitle(), 'cost_code_id' => $usage->getCostCode()?->getId(),
            'work_date' => $usage->getWorkDate()->format('Y-m-d'), 'hours' => intdiv($usage->getHoursTenths(), 10).'.'.($usage->getHoursTenths() % 10),
            'charge' => $this->money->format($usage->getChargeMinor()), 'currency' => $usage->getCurrency(), 'note' => $usage->getNote(), 'recorded_by' => $usage->getRecordedBy()->getUserIdentifier(),
        ];
    }

    public function cost(EquipmentCost $cost): array
    {
        return [
            'id' => $cost->getId(), 'equipment_id' => $cost->getEquipment()->getId(), 'kind' => $cost->getKind(), 'cost_date' => $cost->getCostDate()->format('Y-m-d'),
            'amount' => $this->money->format($cost->getAmountMinor()), 'currency' => $cost->getCurrency(), 'description' => $cost->getDescription(),
            'project_id' => $cost->getProject()?->getId(), 'project_title' => $cost->getProject()?->getTitle(), 'cost_code_id' => $cost->getCostCode()?->getId(),
            'recorded_by' => $cost->getRecordedBy()->getUserIdentifier(),
        ];
    }
}
