<?php

namespace App\Service\Construction;

use App\Entity\CostCode;
use App\Entity\Project;
use App\Repository\BudgetTransferRepository;
use App\Repository\ChangeOrderRepository;

/**
 * The one place that says how far a cost-code budget has moved from its original amount: cost lines of approved
 * change orders plus approved budget transfers (out of one code, into another).
 */
final class BudgetAdjustments
{
    public function __construct(
        private readonly ChangeOrderRepository $changeOrders,
        private readonly BudgetTransferRepository $transfers,
    ) {
    }

    /** @return array<int, int> cost code id => adjustment in minor units */
    public function forProject(Project $project): array
    {
        $adjustments = [];
        foreach ($this->changeOrders->findForProject($project, 'approved') as $changeOrder) {
            foreach ($changeOrder->getCostLines() as $line) {
                $adjustments[$line['cost_code_id']] = ($adjustments[$line['cost_code_id']] ?? 0) + $line['amount_minor'];
            }
        }
        foreach ($this->transfers->findForProject($project, 'approved') as $transfer) {
            $from = (int) $transfer->getFromCostCode()->getId();
            $to = (int) $transfer->getToCostCode()->getId();
            $adjustments[$from] = ($adjustments[$from] ?? 0) - $transfer->getAmountMinor();
            $adjustments[$to] = ($adjustments[$to] ?? 0) + $transfer->getAmountMinor();
        }

        return $adjustments;
    }

    /** Current budget of a cost code: original plus every approved adjustment. */
    public function currentBudget(CostCode $costCode): int
    {
        return $costCode->getBudgetMinor() + ($this->forProject($costCode->getProject())[(int) $costCode->getId()] ?? 0);
    }
}
