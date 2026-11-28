<?php

namespace App\Service\Construction;

use App\Entity\BudgetTransfer;
use App\Entity\Project;
use App\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Budget transfers between cost codes of one project. They move budget without changing the contract value, need a
 * second quantity surveyor to approve, and may not leave the source code with a negative budget.
 */
final class BudgetTransferService
{
    public function __construct(
        private readonly ContractService $contracts,
        private readonly BudgetAdjustments $adjustments,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @param array<string, mixed> $input from_cost_code_id, to_cost_code_id, amount, reason */
    public function request(Project $project, array $input, User $actor): BudgetTransfer
    {
        $this->contracts->contractFor($project);
        if (!is_int($input['from_cost_code_id'] ?? null) || !is_int($input['to_cost_code_id'] ?? null)) {
            throw ConstructionRefused::invalid('Choose the cost code to move budget from and the one to move it to.');
        }
        $from = $this->contracts->costCodeOf($project, $input['from_cost_code_id']);
        $to = $this->contracts->costCodeOf($project, $input['to_cost_code_id']);
        $amount = $this->contracts->amount($input['amount'] ?? null, 'Transfer amount');
        $transfer = ConstructionRefused::guard(static fn (): BudgetTransfer => new BudgetTransfer($from, $to, $amount, (string) ($input['reason'] ?? ''), $actor));
        if ($amount > $this->adjustments->currentBudget($from)) {
            throw new ConstructionRefused(sprintf('%s has only %s of budget to move.', $from->getCode(), (new ConstructionMoney())->format($this->adjustments->currentBudget($from))));
        }
        $this->entityManager->persist($transfer);
        $this->entityManager->flush();

        return $transfer;
    }

    public function decide(BudgetTransfer $transfer, string $decision, ?string $comment, User $actor): BudgetTransfer
    {
        $this->entityManager->wrapInTransaction(function () use ($transfer, $decision, $comment, $actor): void {
            // Decisions of one project are serialized on its contract row, so two approvals cannot overdraw a code.
            $this->entityManager->refresh($this->contracts->contractFor($transfer->getProject()), LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($transfer, LockMode::PESSIMISTIC_WRITE);
            if ($decision === 'approved' && $transfer->getAmountMinor() > $this->adjustments->currentBudget($transfer->getFromCostCode())) {
                throw new ConstructionRefused(sprintf('%s no longer has enough budget for this transfer.', $transfer->getFromCostCode()->getCode()));
            }
            ConstructionRefused::guard(static fn (): BudgetTransfer => $transfer->decide($decision, $actor, $comment));
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Budget transfer decided.', ['budget_transfer_id' => $transfer->getId(), 'project_id' => $transfer->getProject()->getId(), 'decision' => $decision, 'amount_minor' => $transfer->getAmountMinor(), 'actor' => $actor->getUserIdentifier()]);

        return $transfer;
    }
}
