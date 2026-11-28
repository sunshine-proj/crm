<?php

namespace App\Service\Construction;

use App\Entity\ConstructionContract;
use App\Entity\ContractItem;
use App\Entity\CostForecastEntry;
use App\Entity\CostCode;
use App\Entity\Expense;
use App\Entity\Project;
use App\Entity\Task;
use App\Entity\User;
use App\Repository\BudgetTransferRepository;
use App\Repository\ChangeOrderRepository;
use App\Repository\ConstructionContractRepository;
use App\Repository\ContractItemRepository;
use App\Repository\CostCodeRepository;
use App\Repository\ExpenseRepository;
use App\Repository\PaymentApplicationRepository;
use App\Repository\SubcontractAgreementRepository;
use App\Repository\TaskRepository;
use App\Service\FinanceCatalog;
use App\Service\Estimating\EstimateCalculator;
use App\Service\Module\ModuleGate;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The client contract of a construction project, its billable items and its cost codes, and which cost code tasks and
 * expenses are charged to. Original items and cost-code budgets are the baseline: they are locked once billing starts
 * (the first payment application is submitted), after which only change orders move the contract value and budgets.
 */
final class ContractService
{
    public function __construct(
        private readonly ConstructionContractRepository $contracts,
        private readonly ContractItemRepository $items,
        private readonly CostCodeRepository $costCodes,
        private readonly ChangeOrderRepository $changeOrders,
        private readonly PaymentApplicationRepository $applications,
        private readonly SubcontractAgreementRepository $subcontracts,
        private readonly TaskRepository $tasks,
        private readonly BudgetTransferRepository $transfers,
        private readonly ExpenseRepository $expenses,
        private readonly ConstructionMoney $money,
        private readonly EstimateCalculator $calculator,
        private readonly FinanceCatalog $financeCatalog,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    public function contractFor(Project $project): ConstructionContract
    {
        return $this->contracts->findForProject($project) ?? throw ConstructionRefused::notFound('This project has no construction contract yet.');
    }

    /**
     * Creates the contract or updates it. Currency is fixed once items or cost codes exist; retention once billing started.
     *
     * @param array{currency?: ?string, retention_percent?: ?string, tax_code?: ?string, client_reference?: ?string, practical_completion_date?: ?string, defects_liability_end_date?: ?string, advance_amount?: ?string, advance_recovery_percent?: ?string} $input
     */
    public function save(Project $project, array $input, User $actor): ConstructionContract
    {
        if ($project->getClient() === null) {
            throw new ConstructionRefused('Link the project to a client before adding a construction contract.');
        }
        $contract = $this->contracts->findForProject($project);
        $currency = $input['currency'] ?? $contract?->getCurrency();
        if ($currency === null || !$this->financeCatalog->supportsCurrency($currency)) {
            throw ConstructionRefused::invalid('Choose a supported contract currency: EUR, GBP or USD.');
        }
        $retentionBp = isset($input['retention_percent'])
            ? ($this->money->parsePercent($input['retention_percent'], 2_000) ?? throw ConstructionRefused::invalid('Retention must be a percentage from 0 to 20 with at most two decimals.'))
            : ($contract?->getRetentionBp() ?? 100 * (int) $this->modules->setting('construction', 'default_retention_percent'));
        $taxCode = $this->optionalText($input['tax_code'] ?? null, 16, 'Tax code');
        $taxCode = $taxCode !== null ? strtoupper($taxCode) : null;
        $reference = $this->optionalText($input['client_reference'] ?? null, 120, 'Client reference');
        $completion = $this->optionalDate($input['practical_completion_date'] ?? null, 'Practical completion date');
        $defectsEnd = $this->optionalDate($input['defects_liability_end_date'] ?? null, 'Defects liability end date');
        $advance = isset($input['advance_amount']) && $input['advance_amount'] !== '' ? $this->amount($input['advance_amount'], 'Advance payment') : ($contract?->getAdvanceMinor() ?? 0);
        $recoveryBp = isset($input['advance_recovery_percent']) && $input['advance_recovery_percent'] !== ''
            ? ($this->money->parsePercent($input['advance_recovery_percent']) ?? throw ConstructionRefused::invalid('Advance recovery must be a percentage from 0 to 100 with at most two decimals.'))
            : ($contract?->getAdvanceRecoveryBp() ?? 0);

        $created = $contract === null;
        try {
            if ($contract === null) {
                $contract = new ConstructionContract($project, $currency, $retentionBp);
                $this->entityManager->persist($contract);
            } else {
                if ($currency !== $contract->getCurrency()) {
                    if ($this->items->count(['contract' => $contract]) > 0 || $this->costCodes->count(['project' => $project]) > 0) {
                        throw new ConstructionRefused('The contract currency cannot change once items or cost codes exist.');
                    }
                    $contract->changeCurrency($currency);
                }
                $contract->setRetentionBp($retentionBp);
            }
            $contract->describe($taxCode, $reference, $completion, $defectsEnd);
            $contract->setAdvance($advance, $recoveryBp);
        } catch (\InvalidArgumentException $exception) {
            throw ConstructionRefused::invalid($exception->getMessage());
        } catch (\DomainException $exception) {
            throw new ConstructionRefused($exception->getMessage());
        }
        $this->entityManager->flush();
        $this->auditLogger->info($created ? 'Construction contract created.' : 'Construction contract updated.', ['project_id' => $project->getId(), 'actor' => $actor->getUserIdentifier(), 'currency' => $currency, 'retention_bp' => $retentionBp]);

        return $contract;
    }

    /** @param array{code?: ?string, description?: ?string, amount?: ?string, cost_code_id?: ?int} $input */
    public function addItem(Project $project, array $input): ContractItem
    {
        $contract = $this->contractFor($project);
        $this->requireBaselineOpen($contract);
        [$code, $description, $amount, $costCode] = $this->itemFields($project, $input);
        $this->requireFreeItemCode($contract, $code, null);
        $measure = $this->measurement($input);
        if ($measure !== null) {
            $amount = $measure[3];
        }
        $item = ConstructionRefused::guard(static fn (): ContractItem => new ContractItem($contract, $code, $description, $amount, $costCode));
        ConstructionRefused::guard(static fn (): ContractItem => $item->measure($measure[0] ?? null, $measure[1] ?? null, $measure[2] ?? null));
        $this->entityManager->persist($item);
        $this->flushUnique('Another contract item already uses this code.');

        return $item;
    }

    /** @param array{code?: ?string, description?: ?string, amount?: ?string, cost_code_id?: ?int} $input */
    public function updateItem(ContractItem $item, array $input): ContractItem
    {
        if ($item->isVariation()) {
            throw new ConstructionRefused('Variation items follow their change order and cannot be edited.');
        }
        $this->requireBaselineOpen($item->getContract());
        [$code, $description, $amount, $costCode] = $this->itemFields($item->getContract()->getProject(), $input);
        $this->requireFreeItemCode($item->getContract(), $code, $item);
        $measure = $this->measurement($input);
        if ($measure !== null) {
            $amount = $measure[3];
        }
        ConstructionRefused::guard(static fn (): ContractItem => $item->update($code, $description, $amount, $costCode));
        ConstructionRefused::guard(static fn (): ContractItem => $item->measure($measure[0] ?? null, $measure[1] ?? null, $measure[2] ?? null));
        $this->flushUnique('Another contract item already uses this code.');

        return $item;
    }

    public function removeItem(ContractItem $item): void
    {
        if ($item->isVariation()) {
            throw new ConstructionRefused('Variation items follow their change order and cannot be removed.');
        }
        $this->requireBaselineOpen($item->getContract());
        $this->entityManager->remove($item);
        $this->entityManager->flush();
    }

    /** @param array{code?: ?string, name?: ?string, budget?: ?string, forecast_to_complete?: ?string} $input */
    public function addCostCode(Project $project, array $input, User $actor): CostCode
    {
        $contract = $this->contractFor($project);
        $budget = $this->amount($input['budget'] ?? '0', 'Budget');
        if ($contract->isBillingStarted() && $budget !== 0) {
            throw new ConstructionRefused('Billing has started: add the cost code with a zero budget and fund it through a change order.');
        }
        $costCode = ConstructionRefused::guard(static fn (): CostCode => new CostCode($project, (string) ($input['code'] ?? ''), (string) ($input['name'] ?? ''), $budget));
        $this->requireFreeCostCode($costCode);
        if (array_key_exists('forecast_to_complete', $input)) {
            $this->applyForecast($costCode, $input['forecast_to_complete'], $actor);
        }
        $this->entityManager->persist($costCode);
        $this->flushUnique('Another cost code of this project already uses this code.');

        return $costCode;
    }

    /** @param array{code?: ?string, name?: ?string, budget?: ?string, forecast_to_complete?: ?string} $input */
    public function updateCostCode(CostCode $costCode, array $input, User $actor): CostCode
    {
        $contract = $this->contractFor($costCode->getProject());
        ConstructionRefused::guard(static fn (): CostCode => $costCode->rename((string) ($input['code'] ?? $costCode->getCode()), (string) ($input['name'] ?? $costCode->getName())));
        $this->requireFreeCostCode($costCode);
        if (array_key_exists('budget', $input) && $input['budget'] !== null) {
            $budget = $this->amount($input['budget'], 'Budget');
            if ($budget !== $costCode->getBudgetMinor()) {
                if ($contract->isBillingStarted()) {
                    throw new ConstructionRefused('Billing has started: change budgets through a change order.');
                }
                $costCode->setBudgetMinor($budget);
            }
        }
        if (array_key_exists('forecast_to_complete', $input)) {
            $this->applyForecast($costCode, $input['forecast_to_complete'], $actor);
        }
        $this->flushUnique('Another cost code of this project already uses this code.');

        return $costCode;
    }

    public function forecast(CostCode $costCode, ?string $toComplete, User $actor): CostCode
    {
        $this->applyForecast($costCode, $toComplete, $actor);
        $this->entityManager->flush();

        return $costCode;
    }

    public function removeCostCode(CostCode $costCode): void
    {
        $project = $costCode->getProject();
        if ($this->contractFor($project)->isBillingStarted()) {
            throw new ConstructionRefused('Billing has started: cost codes are part of the baseline and cannot be removed.');
        }
        $usedByChangeOrder = false;
        foreach ($this->changeOrders->findForProject($project) as $changeOrder) {
            $usedByChangeOrder = $usedByChangeOrder || in_array($costCode->getId(), array_column($changeOrder->getCostLines(), 'cost_code_id'), true);
        }
        if ($usedByChangeOrder || $this->transfers->countUsing($costCode) > 0 || $this->tasks->count(['costCode' => $costCode]) > 0 || $this->expenses->count(['costCode' => $costCode]) > 0
            || $this->items->count(['costCode' => $costCode]) > 0 || $this->subcontracts->count(['costCode' => $costCode]) > 0) {
            throw new ConstructionRefused('The cost code is used by tasks, expenses, contract items, change orders, budget transfers or subcontracts.');
        }
        $this->entityManager->remove($costCode);
        $this->entityManager->flush();
    }

    public function allocateTask(Task $task, ?int $costCodeId): Task
    {
        $project = $task->getProject() ?? throw new ConstructionRefused('The task is not part of a project.');
        $costCode = $costCodeId !== null ? $this->costCodeOf($project, $costCodeId) : null;
        $task->allocateTo($costCode);
        $this->entityManager->flush();

        return $task;
    }

    public function allocateExpense(Expense $expense, ?int $costCodeId): Expense
    {
        $costCode = $costCodeId !== null ? $this->costCodeOf($expense->getProject(), $costCodeId) : null;
        $expense->allocateTo($costCode);
        $this->entityManager->flush();

        return $expense;
    }

    public function costCodeOf(Project $project, int $id): CostCode
    {
        $costCode = $this->costCodes->find($id);
        if (!$costCode instanceof CostCode || $costCode->getProject()->getId() !== $project->getId()) {
            throw ConstructionRefused::invalid('Choose a cost code of this project.');
        }

        return $costCode;
    }

    public function amount(mixed $value, string $label, bool $allowNegative = false): int
    {
        $minor = is_string($value) ? $this->money->parse($value, $allowNegative) : null;
        if ($minor === null) {
            throw ConstructionRefused::invalid(sprintf('%s must be %san amount with at most two decimals.', $label, $allowNegative ? '' : 'a non-negative '));
        }

        return $minor;
    }

    private function applyForecast(CostCode $costCode, ?string $value, User $actor): void
    {
        $forecast = $value === null || $value === '' ? null : $this->amount($value, 'Forecast to complete');
        $previous = $costCode->getForecastToCompleteMinor();
        $costCode->forecast($forecast, $actor);
        if ($previous !== $forecast) {
            $this->entityManager->persist(new CostForecastEntry($costCode, $previous, $forecast, $actor));
        }
    }

    private function requireFreeItemCode(ConstructionContract $contract, string $code, ?ContractItem $self): void
    {
        $existing = $this->items->findOneBy(['contract' => $contract, 'code' => trim($code)]);
        if ($existing !== null && $existing !== $self) {
            throw new ConstructionRefused('Another contract item already uses this code.');
        }
    }

    private function requireFreeCostCode(CostCode $costCode): void
    {
        $existing = $this->costCodes->findOneBy(['project' => $costCode->getProject(), 'code' => $costCode->getCode()]);
        if ($existing !== null && $existing !== $costCode) {
            throw new ConstructionRefused('Another cost code of this project already uses this code.');
        }
    }

    private function requireBaselineOpen(ConstructionContract $contract): void
    {
        if ($contract->isBillingStarted() || $this->applications->count(['project' => $contract->getProject()]) > 0) {
            throw new ConstructionRefused('Billing has started: change the contract through change orders.');
        }
    }

    /**
     * A measured item (unit, quantity, rate) or null for a lump sum; the amount is quantity × rate, rounded half up.
     *
     * @return array{0: string, 1: int, 2: int, 3: int}|null
     */
    public function measurement(array $input): ?array
    {
        $unit = is_string($input['unit'] ?? null) ? trim($input['unit']) : '';
        if ($unit === '') {
            return null;
        }
        $quantity = is_string($input['quantity'] ?? null) ? $this->money->parseQuantity($input['quantity']) : null;
        if ($quantity === null || $quantity < 1) {
            throw ConstructionRefused::invalid('Quantity must be a positive number with at most three decimals.');
        }
        $rate = $this->amount($input['rate'] ?? null, 'Rate');
        $amount = $this->extend($quantity, $rate);

        return [$unit, $quantity, $rate, $amount];
    }

    /** quantity (thousandths) × rate, rounded half up, within the amount limit. */
    public function extend(int $quantityMilli, int $rateMinor): int
    {
        try {
            $amount = $this->calculator->roundedMulDiv($quantityMilli, $rateMinor, 1000);
        } catch (\Throwable) {
            $amount = PHP_INT_MAX;
        }
        if ($amount > ConstructionMoney::MAX_ABS_MINOR) {
            throw ConstructionRefused::invalid('Quantity × rate is too large.');
        }

        return $amount;
    }

    /** @return array{0: string, 1: string, 2: int, 3: ?CostCode} */
    private function itemFields(Project $project, array $input): array
    {
        $code = trim((string) ($input['code'] ?? ''));
        if (preg_match('/^CO-\d+$/i', $code)) {
            throw ConstructionRefused::invalid('Codes like CO-001 are reserved for change orders.');
        }
        $costCodeId = $input['cost_code_id'] ?? null;

        return [
            $code,
            (string) ($input['description'] ?? ''),
            is_string($input['unit'] ?? null) && trim($input['unit']) !== '' ? 0 : $this->amount($input['amount'] ?? null, 'Amount'),
            $costCodeId !== null ? $this->costCodeOf($project, (int) $costCodeId) : null,
        ];
    }

    private function optionalText(?string $value, int $max, string $label): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        if (mb_strlen(trim($value)) > $max) {
            throw ConstructionRefused::invalid(sprintf('%s is limited to %d characters.', $label, $max));
        }

        return trim($value);
    }

    public function optionalDate(?string $value, string $label): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->date($value, $label);
    }

    public function date(mixed $value, string $label): \DateTimeImmutable
    {
        $date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw ConstructionRefused::invalid(sprintf('%s must be a calendar date (YYYY-MM-DD).', $label));
        }

        return $date;
    }

    private function flushUnique(string $message): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused($message);
        }
    }
}
