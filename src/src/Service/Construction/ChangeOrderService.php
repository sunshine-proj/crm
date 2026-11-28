<?php

namespace App\Service\Construction;

use App\Entity\ChangeOrder;
use App\Entity\ContractItem;
use App\Entity\Project;
use App\Entity\User;
use App\Repository\ChangeOrderRepository;
use App\Repository\ContractItemRepository;
use App\Repository\CostCodeRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use App\Service\Drawings\DrawingService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Change orders (variations) of a construction contract. Approval is the only way the contract value and the cost
 * budgets move once billing has started: it adds a contract item for the price change and the budget adjustments
 * count on their cost codes from then on.
 */
final class ChangeOrderService
{
    public function __construct(
        private readonly ChangeOrderRepository $changeOrders,
        private readonly ContractItemRepository $items,
        private readonly CostCodeRepository $costCodes,
        private readonly ContractService $contracts,
        private readonly BudgetAdjustments $adjustments,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
        private readonly ConstructionMoney $money,
        private readonly DrawingService $files,
    ) {
    }

    /** @param array<string, mixed> $input */
    public function create(Project $project, array $input, User $author): ChangeOrder
    {
        $this->contracts->contractFor($project);
        $fields = $this->fields($project, $input);
        $priced = $this->pricedLines($input) ?? [];
        if ($priced !== []) {
            $fields[3] = array_sum(array_column($priced, 'amount_minor'));
        }
        $changeOrder = ConstructionRefused::guard(fn (): ChangeOrder => new ChangeOrder($project, $this->changeOrders->nextNumber($project), $author, ...$fields));
        ConstructionRefused::guard(static fn (): ChangeOrder => $changeOrder->priceWith($priced));
        $this->entityManager->persist($changeOrder);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another change order was numbered at the same time; please try again.');
        }

        return $changeOrder;
    }

    /** @param array<string, mixed> $input */
    public function update(ChangeOrder $changeOrder, array $input): ChangeOrder
    {
        $fields = $this->fields($changeOrder->getProject(), $input);
        // Without priced_lines the existing lines stay, and they keep setting the price change.
        $priced = $this->pricedLines($input) ?? $changeOrder->getPricedLines();
        if ($priced !== []) {
            $fields[3] = array_sum(array_column($priced, 'amount_minor'));
        }
        ConstructionRefused::guard(static fn (): ChangeOrder => $changeOrder->describe(...$fields)->priceWith($priced));
        $this->entityManager->flush();

        return $changeOrder;
    }

    public function submit(ChangeOrder $changeOrder): ChangeOrder
    {
        ConstructionRefused::guard(static fn (): ChangeOrder => $changeOrder->submit());
        $this->entityManager->flush();

        return $changeOrder;
    }

    public function withdraw(ChangeOrder $changeOrder): ChangeOrder
    {
        ConstructionRefused::guard(static fn (): ChangeOrder => $changeOrder->withdraw());
        $this->entityManager->flush();

        return $changeOrder;
    }

    public function decide(ChangeOrder $changeOrder, string $decision, ?string $comment, User $actor): ChangeOrder
    {
        $project = $changeOrder->getProject();
        $contract = $this->contracts->contractFor($project);
        if ($decision === 'approved') {
            $this->requireBudgetsStayPositive($changeOrder);
            if ($changeOrder->getRevenueMinor() !== 0 && $this->items->findOneBy(['contract' => $contract, 'code' => $changeOrder->getReference()]) !== null) {
                throw new ConstructionRefused(sprintf('A contract item already uses the code %s.', $changeOrder->getReference()));
            }
        }
        $this->entityManager->wrapInTransaction(function () use ($changeOrder, $decision, $comment, $actor, $contract): void {
            // Re-read under a row lock so two concurrent decisions cannot both pass the status check.
            $this->entityManager->refresh($changeOrder, LockMode::PESSIMISTIC_WRITE);
            ConstructionRefused::guard(static fn (): ChangeOrder => $changeOrder->decide($decision, $actor, $comment));
            if ($decision === 'approved' && $changeOrder->getRevenueMinor() !== 0) {
                $this->entityManager->persist(ContractItem::forChangeOrder($contract, $changeOrder));
            }
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Change order decided.', ['change_order_id' => $changeOrder->getId(), 'project_id' => $project->getId(), 'decision' => $decision, 'actor' => $actor->getUserIdentifier()]);

        return $changeOrder;
    }

    /** Stores the client's signed copy of an approved change order (type check and virus scan as for site files). */
    public function attachSignedCopy(ChangeOrder $changeOrder, ?UploadedFile $upload, User $actor): ChangeOrder
    {
        if ($changeOrder->getStatus() !== 'approved') {
            throw new ConstructionRefused('Attach the client\'s signed copy to an approved change order.');
        }
        $file = $this->files->store($changeOrder->getProject(), 'signoff', $upload, $actor);
        ConstructionRefused::guard(static fn (): ChangeOrder => $changeOrder->attachSignedCopy($file));
        $this->entityManager->flush();
        $this->auditLogger->info('Change order signed copy attached.', ['change_order_id' => $changeOrder->getId(), 'site_file_id' => $file->getId(), 'sha256' => $file->getSha256(), 'actor' => $actor->getUserIdentifier()]);

        return $changeOrder;
    }

    public function signedCopyPath(ChangeOrder $changeOrder): string
    {
        $file = $changeOrder->getSignedCopy() ?? throw ConstructionRefused::notFound('No signed copy is attached.');

        return $this->files->path($file);
    }

    /**
     * Priced lines (description, unit, quantity, rate) like bill items: each amount is quantity × rate rounded half
     * up, and a non-empty list sets the price change to its sum. A negative rate prices an omission. Without the
     * priced_lines key (null) the caller keeps the current lines; an empty list removes them and keeps the entered
     * price change.
     *
     * @param array<string, mixed> $input
     * @return list<array{description: string, unit: string, quantity_milli: int, rate_minor: int, amount_minor: int}>|null
     */
    private function pricedLines(array $input): ?array
    {
        if (!array_key_exists('priced_lines', $input) || $input['priced_lines'] === null) {
            return null;
        }
        $raw = $input['priced_lines'];
        if (!is_array($raw) || count($raw) > 100) {
            throw ConstructionRefused::invalid('Give at most 100 priced lines.');
        }
        $lines = [];
        foreach (array_values($raw) as $index => $line) {
            $position = $index + 1;
            $description = is_array($line) && is_string($line['description'] ?? null) ? trim($line['description']) : '';
            $unit = is_array($line) && is_string($line['unit'] ?? null) ? trim($line['unit']) : '';
            if ($description === '' || mb_strlen($description) > 255 || $unit === '' || mb_strlen($unit) > 16) {
                throw ConstructionRefused::invalid(sprintf('Priced line %d needs a description (up to 255 characters) and a unit (up to 16).', $position));
            }
            $quantity = is_string($line['quantity'] ?? null) ? $this->money->parseQuantity($line['quantity']) : null;
            if ($quantity === null || $quantity < 1) {
                throw ConstructionRefused::invalid(sprintf('Priced line %d: quantity must be a positive number with at most three decimals.', $position));
            }
            $rate = $this->contracts->amount($line['rate'] ?? null, sprintf('Rate of priced line %d', $position), true);
            $amount = $this->contracts->extend($quantity, abs($rate)) * ($rate < 0 ? -1 : 1);
            $lines[] = ['description' => $description, 'unit' => $unit, 'quantity_milli' => $quantity, 'rate_minor' => $rate, 'amount_minor' => $amount];
        }
        if (abs(array_sum(array_column($lines, 'amount_minor'))) > ConstructionMoney::MAX_ABS_MINOR) {
            throw ConstructionRefused::invalid('The priced lines add up to more than the amount limit.');
        }

        return $lines;
    }

    private function requireBudgetsStayPositive(ChangeOrder $changeOrder): void
    {
        $adjustments = $this->adjustments->forProject($changeOrder->getProject());
        foreach ($changeOrder->getCostLines() as $line) {
            $costCode = $this->costCodes->find($line['cost_code_id']);
            if ($costCode === null) {
                throw new ConstructionRefused('A cost code of this change order no longer exists.');
            }
            if ($costCode->getBudgetMinor() + ($adjustments[$line['cost_code_id']] ?? 0) + $line['amount_minor'] < 0) {
                throw new ConstructionRefused(sprintf('The change order would make the budget of %s negative.', $costCode->getCode()));
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: string, 1: string, 2: string, 3: int, 4: list<array{cost_code_id: int, amount_minor: int}>, 5: int, 6: ?string}
     */
    private function fields(Project $project, array $input): array
    {
        $lines = [];
        $rawLines = $input['cost_lines'] ?? [];
        if (!is_array($rawLines) || count($rawLines) > 50) {
            throw ConstructionRefused::invalid('Give at most 50 cost lines.');
        }
        foreach ($rawLines as $line) {
            if (!is_array($line) || !isset($line['cost_code_id']) || !is_int($line['cost_code_id'])) {
                throw ConstructionRefused::invalid('Each cost line needs a cost_code_id and an amount.');
            }
            $costCode = $this->contracts->costCodeOf($project, $line['cost_code_id']);
            $amount = $this->contracts->amount($line['amount'] ?? null, 'Cost line amount', true);
            if ($amount === 0 || in_array($costCode->getId(), array_column($lines, 'cost_code_id'), true)) {
                throw ConstructionRefused::invalid('Cost lines must be non-zero and name each cost code once.');
            }
            $lines[] = ['cost_code_id' => (int) $costCode->getId(), 'amount_minor' => $amount];
        }
        $days = $input['time_impact_days'] ?? 0;
        if (!is_int($days)) {
            throw ConstructionRefused::invalid('Time impact must be a whole number of days.');
        }
        $reference = isset($input['client_reference']) && is_string($input['client_reference']) && trim($input['client_reference']) !== '' ? trim($input['client_reference']) : null;
        if ($reference !== null && mb_strlen($reference) > 120) {
            throw ConstructionRefused::invalid('Client reference is limited to 120 characters.');
        }

        return [
            (string) ($input['title'] ?? ''),
            (string) ($input['description'] ?? ''),
            (string) ($input['origin'] ?? 'client_instruction'),
            $this->contracts->amount($input['revenue'] ?? '0', 'Price change', true),
            $lines,
            $days,
            $reference,
        ];
    }
}
