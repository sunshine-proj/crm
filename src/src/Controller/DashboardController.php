<?php

namespace App\Controller;

use App\Dto\DashboardSummary;
use App\Entity\ProjectStatus;
use App\Entity\User;
use App\Repository\ClientRepository;
use App\Repository\PunchItemRepository;
use App\Repository\PurchaseOrderRepository;
use App\Repository\RfiRepository;
use App\Repository\SalesDocumentRepository;
use App\Service\Module\BusinessProfileCatalog;
use App\Service\Module\BusinessProfileSwitch;
use App\Service\Module\ModuleGate;
use App\Repository\ProjectRepository;
use App\Repository\TaskRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class DashboardController extends AbstractController
{
    public function __construct(
        private readonly ClientRepository $clientRepository,
        private readonly ProjectRepository $projectRepository,
        private readonly TaskRepository $taskRepository,
        private readonly BusinessProfileSwitch $profiles,
        private readonly ModuleGate $modules,
        private readonly SalesDocumentRepository $salesDocuments,
        private readonly PurchaseOrderRepository $purchaseOrders,
        private readonly RfiRepository $rfis,
        private readonly PunchItemRepository $punchItems,
        private readonly \App\Repository\OnlineOrderRepository $onlineOrders,
    ) {
    }

    #[Route('/api/dashboard/summary', name: 'api_dashboard_summary', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function summary(): JsonResponse
    {
        return $this->json(new DashboardSummary(
            client_count: $this->clientRepository->count([]),
            active_project_count: $this->projectRepository->countWithStatus(ProjectStatus::Active),
            open_task_count: $this->taskRepository->countOpen(),
            metrics: $this->profileMetrics(),
        ));
    }

    /**
     * Figures the active business profiles add, counted only for modules the user can use (the dashboard itself is
     * core, so it must not reveal the size of a module the user cannot open).
     *
     * @return list<array{key: string, label: string, value: int}>
     */
    private function profileMetrics(): array
    {
        $user = $this->getUser();
        $metrics = [];
        foreach (BusinessProfileCatalog::experience($this->profiles->activeKeys())['dashboard']['metrics'] as $key) {
            $definition = BusinessProfileCatalog::METRICS[$key];
            if (!$user instanceof User || !$this->modules->isAvailableTo($definition['module'], $user)) {
                continue;
            }
            $value = match ($key) {
                'open_sales_orders' => $this->salesDocuments->count(['type' => 'sales_order', 'status' => ['open', 'partially_shipped']]),
                'purchase_orders_awaiting_delivery' => $this->purchaseOrders->count(['status' => ['open', 'partially_received']]),
                'open_rfis' => $this->rfis->count(['status' => 'open']),
                'open_punch_items' => $this->punchItems->count(['status' => ['open', 'ready_for_inspection']]),
                'online_orders_awaiting_payment' => $this->onlineOrders->countAwaitingPayment(),
                'online_orders_to_ship' => $this->onlineOrders->countToShip(),
            };
            $metrics[] = ['key' => $key, 'label' => $definition['label'], 'value' => $value];
        }

        return $metrics;
    }
}