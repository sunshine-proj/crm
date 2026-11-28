<?php

namespace App\Controller;

use App\Dto\BudgetTransferInput;
use App\Dto\ChangeOrderDecisionInput;
use App\Dto\ChangeOrderInput;
use App\Dto\ConstructionContractInput;
use App\Dto\ContractItemInput;
use App\Dto\CostAllocationInput;
use App\Dto\CostCodeInput;
use App\Dto\CostForecastInput;
use App\Entity\BudgetTransfer;
use App\Entity\ChangeOrder;
use App\Entity\ContractItem;
use App\Entity\CostCode;
use App\Entity\Expense;
use App\Entity\Task;
use App\Entity\User;
use App\Repository\BudgetTransferRepository;
use App\Repository\ChangeOrderRepository;
use App\Repository\ConstructionContractRepository;
use App\Repository\ContractItemRepository;
use App\Repository\CostCodeRepository;
use App\Repository\CostForecastEntryRepository;
use App\Repository\ExpenseRepository;
use App\Repository\TaskRepository;
use App\Service\Construction\BudgetTransferService;
use App\Service\Construction\ChangeOrderService;
use App\Service\Construction\ConstructionPdfService;
use App\Service\Construction\ConstructionMoney;
use App\Service\Construction\ConstructionPresenter;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\ContractService;
use App\Service\Construction\CostControlService;
use App\Service\Construction\PortfolioService;
use App\Service\Module\ModuleGate;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Commercial side of a construction project for quantity surveyors (ROLE_QUANTITY_SURVEYOR, inherited by
 * administrators): the client contract and its items, cost codes and their budgets and forecasts, which cost code
 * tasks and expenses are charged to, the cost report, and change orders.
 */
#[Route('/api/construction', name: 'api_construction_')]
#[IsGranted('ROLE_QUANTITY_SURVEYOR')]
final class ConstructionController extends ConstructionApiController
{
    public function __construct(
        private readonly ContractService $contracts,
        private readonly ChangeOrderService $changeOrders,
        private readonly CostControlService $costControl,
        private readonly ConstructionPresenter $presenter,
        private readonly ConstructionContractRepository $contractRepository,
        private readonly ContractItemRepository $itemRepository,
        private readonly CostCodeRepository $costCodeRepository,
        private readonly ChangeOrderRepository $changeOrderRepository,
        private readonly TaskRepository $taskRepository,
        private readonly ExpenseRepository $expenseRepository,
        private readonly ConstructionMoney $money,
        private readonly ModuleGate $modules,
        private readonly BudgetTransferService $transfers,
        private readonly BudgetTransferRepository $transferRepository,
        private readonly CostForecastEntryRepository $forecastHistory,
        private readonly ConstructionPdfService $pdf,
        private readonly PortfolioService $portfolio,
    ) {
    }

    #[Route('/projects/{id<\d+>}/contract', name: 'contract_show', methods: ['GET'])]
    public function contract(int $id): Response
    {
        return $this->respond(function () use ($id): array {
            $contract = $this->contracts->contractFor($this->project($id));

            return $this->presenter->contract($contract, $this->itemRepository->findForContract($contract));
        });
    }

    #[Route('/projects/{id<\d+>}/contract', name: 'contract_save', methods: ['PUT'])]
    public function saveContract(int $id, #[MapRequestPayload] ConstructionContractInput $input): Response
    {
        return $this->respond(function (User $user) use ($id, $input): array {
            $contract = $this->contracts->save($this->project($id), $input->toArray(), $user);

            return $this->presenter->contract($contract, $this->itemRepository->findForContract($contract));
        });
    }

    #[Route('/projects/{id<\d+>}/contract/items', name: 'contract_items_create', methods: ['POST'])]
    public function createItem(int $id, #[MapRequestPayload] ContractItemInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->item($this->contracts->addItem($this->project($id), $input->toArray())), JsonResponse::HTTP_CREATED);
    }

    #[Route('/contract-items/{id<\d+>}', name: 'contract_items_update', methods: ['PUT'])]
    public function updateItem(int $id, #[MapRequestPayload] ContractItemInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->item($this->contracts->updateItem($this->item($id), $input->toArray())));
    }

    #[Route('/contract-items/{id<\d+>}', name: 'contract_items_delete', methods: ['DELETE'])]
    public function deleteItem(int $id): Response
    {
        return $this->respond(function () use ($id): JsonResponse {
            $this->contracts->removeItem($this->item($id));

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        });
    }

    #[Route('/projects/{id<\d+>}/cost-codes', name: 'cost_codes_list', methods: ['GET'])]
    public function costCodes(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->costCode(...), $this->costCodeRepository->findForProject($this->project($id))));
    }

    #[Route('/projects/{id<\d+>}/cost-codes', name: 'cost_codes_create', methods: ['POST'])]
    public function createCostCode(int $id, #[MapRequestPayload] CostCodeInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->costCode($this->contracts->addCostCode($this->project($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/cost-codes/{id<\d+>}', name: 'cost_codes_update', methods: ['PUT'])]
    public function updateCostCode(int $id, #[MapRequestPayload] CostCodeInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->costCode($this->contracts->updateCostCode($this->costCode($id), $input->toArray(), $user)));
    }

    #[Route('/cost-codes/{id<\d+>}/forecast', name: 'cost_codes_forecast', methods: ['PUT'])]
    public function forecast(int $id, #[MapRequestPayload] CostForecastInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->costCode($this->contracts->forecast($this->costCode($id), $input->forecast_to_complete, $user)));
    }

    #[Route('/cost-codes/{id<\d+>}/forecast-history', name: 'cost_codes_forecast_history', methods: ['GET'])]
    public function forecastHistory(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->forecastEntry(...), $this->forecastHistory->findForCostCode($this->costCode($id))));
    }

    #[Route('/projects/{id<\d+>}/budget-transfers', name: 'budget_transfers_list', methods: ['GET'])]
    public function budgetTransfers(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->transfer(...), $this->transferRepository->findForProject($this->project($id))));
    }

    #[Route('/projects/{id<\d+>}/budget-transfers', name: 'budget_transfers_create', methods: ['POST'])]
    public function requestTransfer(int $id, #[MapRequestPayload] BudgetTransferInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->transfer($this->transfers->request($this->project($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/budget-transfers/{id<\d+>}/decision', name: 'budget_transfers_decide', methods: ['POST'])]
    public function decideTransfer(int $id, #[MapRequestPayload] ChangeOrderDecisionInput $input): Response
    {
        return $this->respond(function (User $user) use ($id, $input): array {
            $transfer = $this->found($this->transferRepository->find($id), 'Budget transfer');

            return $this->presenter->transfer($this->transfers->decide($transfer, (string) $input->decision, $input->comment, $user));
        });
    }

    #[Route('/cost-codes/{id<\d+>}', name: 'cost_codes_delete', methods: ['DELETE'])]
    public function deleteCostCode(int $id): Response
    {
        return $this->respond(function () use ($id): JsonResponse {
            $this->contracts->removeCostCode($this->costCode($id));

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        });
    }

    /** Tasks and expenses of the project with the cost code each is charged to. */
    #[Route('/projects/{id<\d+>}/allocations', name: 'allocations_list', methods: ['GET'])]
    public function allocations(int $id): Response
    {
        return $this->respond(function () use ($id): array {
            $project = $this->project($id);
            $expenses = $this->modules->isEnabled('project_operations') ? $this->expenseRepository->findFiltered($id) : [];

            return [
                'tasks' => array_map(static fn (Task $task): array => ['id' => $task->getId(), 'title' => $task->getTitle(), 'status' => $task->getStatus()->value, 'cost_code_id' => $task->getCostCode()?->getId()], $this->taskRepository->findBy(['project' => $project], ['id' => 'ASC'])),
                'expenses' => array_map(fn (Expense $expense): array => ['id' => $expense->getId(), 'description' => $expense->getDescription(), 'expense_date' => $expense->getExpenseDate()->format('Y-m-d'), 'amount' => $this->money->format($expense->getAmountMinor()), 'currency' => $expense->getCurrency(), 'status' => $expense->getStatus(), 'cost_code_id' => $expense->getCostCode()?->getId()], $expenses),
            ];
        });
    }

    #[Route('/tasks/{id<\d+>}/cost-code', name: 'allocations_task', methods: ['PUT'])]
    public function allocateTask(int $id, #[MapRequestPayload] CostAllocationInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            $task = $this->contracts->allocateTask($this->found($this->taskRepository->find($id), 'Task'), $input->cost_code_id);

            return ['id' => $task->getId(), 'cost_code_id' => $task->getCostCode()?->getId()];
        });
    }

    #[Route('/expenses/{id<\d+>}/cost-code', name: 'allocations_expense', methods: ['PUT'])]
    public function allocateExpense(int $id, #[MapRequestPayload] CostAllocationInput $input): Response
    {
        return $this->respond(function () use ($id, $input): array {
            $expense = $this->contracts->allocateExpense($this->found($this->expenseRepository->find($id), 'Expense'), $input->cost_code_id);

            return ['id' => $expense->getId(), 'cost_code_id' => $expense->getCostCode()?->getId()];
        });
    }

    #[Route('/projects/{id<\d+>}/cost-report', name: 'cost_report', methods: ['GET'])]
    public function costReport(int $id): Response
    {
        return $this->respond(fn (): array => $this->costControl->toArray($this->costControl->report($this->project($id))));
    }

    /** Records behind one cost-report row; without cost_code_id, the unallocated row. */
    #[Route('/projects/{id<\d+>}/cost-report/sources', name: 'cost_report_sources', methods: ['GET'])]
    public function costSources(int $id, Request $request): Response
    {
        return $this->respond(function () use ($id, $request): array {
            $raw = $request->query->get('cost_code_id');
            if ($raw !== null && $raw !== '' && !ctype_digit($raw)) {
                throw ConstructionRefused::invalid('cost_code_id must be a positive integer.');
            }

            return $this->costControl->sources($this->project($id), $raw !== null && $raw !== '' ? (int) $raw : null);
        });
    }

    #[Route('/portfolio', name: 'portfolio', methods: ['GET'])]
    public function portfolio(Request $request): Response
    {
        return $this->respond(fn (): array => $this->portfolio->overview($request->query->getBoolean('include_finished')));
    }

    #[Route('/projects/{id<\d+>}/change-orders', name: 'change_orders_list', methods: ['GET'])]
    public function changeOrders(int $id, Request $request): Response
    {
        return $this->respond(function () use ($id, $request): array {
            $status = $request->query->get('status');
            if ($status !== null && !in_array($status, ChangeOrder::STATUSES, true)) {
                throw ConstructionRefused::invalid('Unknown change order status.');
            }

            return array_map($this->presenter->changeOrder(...), $this->changeOrderRepository->findForProject($this->project($id), $status));
        });
    }

    #[Route('/projects/{id<\d+>}/change-orders', name: 'change_orders_create', methods: ['POST'])]
    public function createChangeOrder(int $id, #[MapRequestPayload] ChangeOrderInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->changeOrder($this->changeOrders->create($this->project($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/change-orders/{id<\d+>}', name: 'change_orders_update', methods: ['PUT'])]
    public function updateChangeOrder(int $id, #[MapRequestPayload] ChangeOrderInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->changeOrder($this->changeOrders->update($this->changeOrder($id), $input->toArray())));
    }

    #[Route('/change-orders/{id<\d+>}/submit', name: 'change_orders_submit', methods: ['POST'])]
    public function submitChangeOrder(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->changeOrder($this->changeOrders->submit($this->changeOrder($id))));
    }

    #[Route('/change-orders/{id<\d+>}/decision', name: 'change_orders_decide', methods: ['POST'])]
    public function decideChangeOrder(int $id, #[MapRequestPayload] ChangeOrderDecisionInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->changeOrder($this->changeOrders->decide($this->changeOrder($id), (string) $input->decision, $input->comment, $user)));
    }

    #[Route('/change-orders/{id<\d+>}/withdraw', name: 'change_orders_withdraw', methods: ['POST'])]
    public function withdrawChangeOrder(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->changeOrder($this->changeOrders->withdraw($this->changeOrder($id))));
    }

    #[Route('/change-orders/{id<\d+>}/pdf', name: 'change_orders_pdf', methods: ['GET'])]
    public function changeOrderPdf(int $id): Response
    {
        return $this->respond(function () use ($id): Response {
            $changeOrder = $this->changeOrder($id);
            $project = $changeOrder->getProject();
            $codes = [];
            foreach ($this->costCodeRepository->findForProject($project) as $code) {
                $codes[(int) $code->getId()] = $code;
            }

            return $this->pdfResponse($this->pdf->changeOrder($changeOrder, $this->contracts->contractFor($project)->getCurrency(), $codes), strtolower($changeOrder->getReference()).'.pdf');
        });
    }

    private function item(int $id): ContractItem
    {
        return $this->found($this->itemRepository->find($id), 'Contract item');
    }

    private function costCode(int $id): CostCode
    {
        return $this->found($this->costCodeRepository->find($id), 'Cost code');
    }

    private function changeOrder(int $id): ChangeOrder
    {
        return $this->found($this->changeOrderRepository->find($id), 'Change order');
    }
}
