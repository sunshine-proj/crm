<?php

namespace App\Controller;

use App\Dto\EquipmentInput;
use App\Entity\Equipment;
use App\Entity\EquipmentUsage;
use App\Entity\User;
use App\Entity\CostCode;
use App\Repository\CostCodeRepository;
use App\Repository\EquipmentCostRepository;
use App\Repository\EquipmentRepository;
use App\Repository\EquipmentUsageRepository;
use App\Service\Equipment\EquipmentPresenter;
use App\Service\Equipment\EquipmentService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Equipment and plant. Everyone can see the register and usage; site managers keep the register and running costs;
 * usage is logged by whoever runs the project's site (checked in EquipmentService).
 */
#[Route('/api/equipment', name: 'api_equipment_')]
final class EquipmentController extends ConstructionApiController
{
    public function __construct(
        private readonly EquipmentService $service,
        private readonly EquipmentPresenter $presenter,
        private readonly EquipmentRepository $equipment,
        private readonly EquipmentUsageRepository $usage,
        private readonly EquipmentCostRepository $costs,
        private readonly CostCodeRepository $costCodes,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function list(Request $request): Response
    {
        return $this->respond(function () use ($request): array {
            $criteria = $request->query->getBoolean('include_retired') ? [] : ['retired' => false];
            if (($project = $request->query->get('project_id')) !== null && ctype_digit($project)) {
                $criteria['currentProject'] = (int) $project;
            }

            return array_map(fn (Equipment $item): array => $this->presenter->equipment($item, $this->today()), $this->equipment->findBy($criteria, ['code' => 'ASC']));
        });
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[IsGranted('ROLE_SITE_MANAGER')]
    public function create(#[MapRequestPayload] EquipmentInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->equipment($this->service->save(null, $input->toArray()), $this->today()), JsonResponse::HTTP_CREATED);
    }

    #[Route('/{id<\d+>}', name: 'update', methods: ['PUT'])]
    #[IsGranted('ROLE_SITE_MANAGER')]
    public function update(int $id, #[MapRequestPayload] EquipmentInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->equipment($this->service->save($this->machine($id), $input->toArray()), $this->today()));
    }

    #[Route('/{id<\d+>}/assign', name: 'assign', methods: ['POST'])]
    #[IsGranted('ROLE_SITE_MANAGER')]
    public function assign(int $id, #[MapRequestPayload] EquipmentInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->equipment($this->service->assign($this->machine($id), $input->project_id), $this->today()));
    }

    #[Route('/{id<\d+>}/off-hire', name: 'off_hire', methods: ['POST'])]
    #[IsGranted('ROLE_SITE_MANAGER')]
    public function offHire(int $id, #[MapRequestPayload] EquipmentInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->equipment($this->service->offHire($this->machine($id), $input->off_hire_date), $this->today()));
    }

    #[Route('/{id<\d+>}/retire', name: 'retire', methods: ['POST'])]
    #[IsGranted('ROLE_SITE_MANAGER')]
    public function retire(int $id): Response
    {
        return $this->respond(fn (): array => $this->presenter->equipment($this->service->retire($this->machine($id)), $this->today()));
    }

    #[Route('/{id<\d+>}/usage', name: 'usage_list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function usage(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->usage(...), $this->usage->findBy(['equipment' => $this->machine($id)], ['workDate' => 'DESC', 'id' => 'DESC'], 200)));
    }

    #[Route('/{id<\d+>}/usage', name: 'usage_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function logUsage(int $id, #[MapRequestPayload] EquipmentInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->usage($this->service->logUsage($this->machine($id), $input->toArray(), $user, $this->today())), JsonResponse::HTTP_CREATED);
    }

    #[Route('/projects/{id<\d+>}/usage', name: 'project_usage', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function projectUsage(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->usage(...), $this->usage->findBy(['project' => $this->project($id)], ['workDate' => 'DESC', 'id' => 'DESC'], 200)));
    }

    /** Cost codes of a project for charging equipment (code and name only, no budgets). */
    #[Route('/projects/{id<\d+>}/cost-codes', name: 'project_cost_codes', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function projectCostCodes(int $id): Response
    {
        return $this->respond(fn (): array => array_map(static fn (CostCode $code): array => ['id' => $code->getId(), 'code' => $code->getCode(), 'name' => $code->getName()], $this->costCodes->findForProject($this->project($id))));
    }

    #[Route('/{id<\d+>}/costs', name: 'costs_list', methods: ['GET'])]
    #[IsGranted('ROLE_SITE_MANAGER')]
    public function costs(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->cost(...), $this->costs->findBy(['equipment' => $this->machine($id)], ['costDate' => 'DESC', 'id' => 'DESC'], 200)));
    }

    #[Route('/{id<\d+>}/costs', name: 'costs_create', methods: ['POST'])]
    #[IsGranted('ROLE_SITE_MANAGER')]
    public function recordCost(int $id, #[MapRequestPayload] EquipmentInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->cost($this->service->recordCost($this->machine($id), $input->toArray(), $user)), JsonResponse::HTTP_CREATED);
    }

    private function machine(int $id): Equipment
    {
        return $this->found($this->equipment->find($id), 'Equipment');
    }

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today');
    }
}
