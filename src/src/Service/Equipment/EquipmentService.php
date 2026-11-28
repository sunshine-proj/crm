<?php

namespace App\Service\Equipment;

use App\Entity\CostCode;
use App\Entity\Equipment;
use App\Entity\EquipmentCost;
use App\Entity\EquipmentUsage;
use App\Entity\Project;
use App\Entity\Supplier;
use App\Entity\User;
use App\Repository\CostCodeRepository;
use App\Repository\EquipmentRepository;
use App\Repository\ProjectRepository;
use App\Repository\SupplierRepository;
use App\Repository\UserRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\ContractService;
use App\Service\Construction\SiteAccess;
use App\Service\FinanceCatalog;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Equipment register and plant costs. Site managers keep the register (assignments, hire, service and inspection
 * dates, running costs); whoever runs a project's site logs its usage, which is charged to the project at the
 * machine's internal rate.
 */
final class EquipmentService
{
    public function __construct(
        private readonly EquipmentRepository $equipment,
        private readonly ProjectRepository $projects,
        private readonly SupplierRepository $suppliers,
        private readonly UserRepository $users,
        private readonly CostCodeRepository $costCodes,
        private readonly ContractService $contracts,
        private readonly SiteAccess $siteAccess,
        private readonly FinanceCatalog $financeCatalog,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $input */
    public function save(?Equipment $equipment, array $input): Equipment
    {
        $rate = $this->contracts->amount($input['charge_rate'] ?? ($equipment !== null ? (string) $this->format($equipment->getChargeRateMinor()) : null), 'Charge-out rate');
        if ($equipment === null) {
            $currency = (string) ($input['currency'] ?? '');
            if (!$this->financeCatalog->supportsCurrency($currency)) {
                throw ConstructionRefused::invalid('Choose a supported currency: EUR, GBP or USD.');
            }
            $equipment = ConstructionRefused::guard(static fn (): Equipment => new Equipment((string) ($input['code'] ?? ''), (string) ($input['name'] ?? ''), (string) ($input['category'] ?? ''), (string) ($input['ownership'] ?? ''), $currency, $rate));
            $this->entityManager->persist($equipment);
        }
        ConstructionRefused::guard(static fn (): Equipment => $equipment->describe((string) ($input['code'] ?? $equipment->getCode()), (string) ($input['name'] ?? $equipment->getName()), (string) ($input['category'] ?? $equipment->getCategory()), array_key_exists('serial_number', $input) ? $input['serial_number'] : $equipment->getSerialNumber(), $rate));
        $existing = $this->equipment->findOneBy(['code' => $equipment->getCode()]);
        if ($existing !== null && $existing !== $equipment) {
            throw new ConstructionRefused('Another machine already uses this code.');
        }
        $responsible = $equipment->getResponsible();
        if (array_key_exists('responsible_id', $input)) {
            $responsible = $input['responsible_id'] !== null ? $this->users->find((int) $input['responsible_id']) : null;
            if ($input['responsible_id'] !== null && $responsible === null) {
                throw ConstructionRefused::invalid('The responsible person does not exist.');
            }
        }
        $service = array_key_exists('next_service_date', $input) ? $this->contracts->optionalDate($input['next_service_date'], 'Next service') : $equipment->getNextServiceDate();
        $inspection = array_key_exists('inspection_valid_until', $input) ? $this->contracts->optionalDate($input['inspection_valid_until'], 'Inspection valid until') : $equipment->getInspectionValidUntil();
        $equipment->maintain($service, $inspection, $responsible);
        if ($equipment->isHired() && isset($input['hire_supplier_id'])) {
            $supplier = $this->suppliers->find((int) $input['hire_supplier_id']);
            if (!$supplier instanceof Supplier) {
                throw ConstructionRefused::invalid('Choose the hire company from the suppliers.');
            }
            $daily = $this->contracts->amount($input['hire_rate'] ?? null, 'Daily hire rate');
            $onHire = $this->contracts->date($input['on_hire_date'] ?? null, 'On-hire date');
            $offHire = $this->contracts->optionalDate($input['planned_off_hire_date'] ?? null, 'Planned off-hire date');
            ConstructionRefused::guard(static fn (): Equipment => $equipment->hire($supplier, $daily, $onHire, $offHire));
        } elseif ($equipment->isHired() && $equipment->getHireSupplier() === null) {
            throw ConstructionRefused::invalid('Hired equipment needs the hire company, daily rate and on-hire date.');
        }
        if (isset($input['meter_hours'])) {
            $tenths = $this->tenths($input['meter_hours'], 'Hours meter', 10_000_000);
            ConstructionRefused::guard(static fn (): Equipment => $equipment->readMeter($tenths));
        }
        $this->entityManager->flush();

        return $equipment;
    }

    public function assign(Equipment $equipment, ?int $projectId): Equipment
    {
        $project = $projectId !== null ? $this->projects->find($projectId) : null;
        if ($projectId !== null && !$project instanceof Project) {
            throw ConstructionRefused::notFound('Project not found.');
        }
        ConstructionRefused::guard(static fn (): Equipment => $equipment->assignTo($project));
        $this->entityManager->flush();

        return $equipment;
    }

    public function offHire(Equipment $equipment, mixed $date): Equipment
    {
        $on = $this->contracts->date($date, 'Off-hire date');
        ConstructionRefused::guard(static fn (): Equipment => $equipment->offHire($on));
        $this->entityManager->flush();

        return $equipment;
    }

    public function retire(Equipment $equipment): Equipment
    {
        ConstructionRefused::guard(static fn (): Equipment => $equipment->retire());
        $this->entityManager->flush();

        return $equipment;
    }

    /** @param array<string, mixed> $input project_id, cost_code_id, work_date, hours, meter_hours, note */
    public function logUsage(Equipment $equipment, array $input, User $actor, \DateTimeImmutable $today): EquipmentUsage
    {
        $project = $this->projects->find((int) ($input['project_id'] ?? 0)) ?? throw ConstructionRefused::notFound('Project not found.');
        if (!$this->siteAccess->canManageSite($actor, $project)) {
            throw ConstructionRefused::forbidden('Only a site manager or the project manager can log equipment use on this project.');
        }
        if ($equipment->isRetired()) {
            throw new ConstructionRefused('Retired equipment cannot be used.');
        }
        $date = $this->contracts->date($input['work_date'] ?? null, 'Work date');
        if ($date > $today) {
            throw ConstructionRefused::invalid('Usage cannot be logged for a future day.');
        }
        $usage = ConstructionRefused::guard(fn (): EquipmentUsage => new EquipmentUsage($equipment, $project, $this->costCode($project, $input['cost_code_id'] ?? null), $date, $this->tenths($input['hours'] ?? null, 'Hours', 240), (string) ($input['note'] ?? ''), $actor));
        if (isset($input['meter_hours'])) {
            $tenths = $this->tenths($input['meter_hours'], 'Hours meter', 10_000_000);
            ConstructionRefused::guard(static fn (): Equipment => $equipment->readMeter($tenths));
        }
        $this->entityManager->persist($usage);
        $this->entityManager->flush();

        return $usage;
    }

    /** @param array<string, mixed> $input kind, cost_date, amount, description, project_id, cost_code_id */
    public function recordCost(Equipment $equipment, array $input, User $actor): EquipmentCost
    {
        $project = isset($input['project_id']) ? ($this->projects->find((int) $input['project_id']) ?? throw ConstructionRefused::notFound('Project not found.')) : null;
        $costCode = $project !== null ? $this->costCode($project, $input['cost_code_id'] ?? null) : null;
        $cost = ConstructionRefused::guard(fn (): EquipmentCost => new EquipmentCost($equipment, (string) ($input['kind'] ?? ''), $this->contracts->date($input['cost_date'] ?? null, 'Cost date'), $this->contracts->amount($input['amount'] ?? null, 'Amount'), (string) ($input['description'] ?? ''), $project, $costCode, $actor));
        $this->entityManager->persist($cost);
        $this->entityManager->flush();

        return $cost;
    }

    /** "7.5" hours → 75 tenths. */
    public function tenths(mixed $value, string $label, int $max): int
    {
        if (!is_string($value) || !preg_match('/^(0|[1-9]\d{0,6})(?:\.(\d))?$/D', trim($value), $matches)) {
            throw ConstructionRefused::invalid(sprintf('%s must be hours with at most one decimal.', $label));
        }
        $tenths = (int) $matches[1] * 10 + (int) ($matches[2] ?? 0);
        if ($tenths > $max) {
            throw ConstructionRefused::invalid(sprintf('%s is too large.', $label));
        }

        return $tenths;
    }

    private function costCode(Project $project, mixed $id): ?CostCode
    {
        return $id !== null && $id !== '' ? $this->contracts->costCodeOf($project, (int) $id) : null;
    }

    private function format(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
