<?php

namespace App\Controller;

use App\Dto\CrewTimeInput;
use App\Dto\PunchItemInput;
use App\Dto\RfiInput;
use App\Dto\WarrantyClaimInput;
use App\Entity\CrewTimesheet;
use App\Entity\PunchItem;
use App\Entity\Rfi;
use App\Entity\User;
use App\Entity\WarrantyClaim;
use App\Repository\CrewTimesheetRepository;
use App\Repository\PunchItemRepository;
use App\Repository\RfiRepository;
use App\Repository\WarrantyClaimRepository;
use App\Service\Safety\SafetyPresenter;
use App\Service\Construction\ConstructionPresenter;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\CrewTimeService;
use App\Service\Construction\SiteAccess;
use App\Service\Construction\SiteRecordsService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * RFIs, the punch list and crew time of a construction project. RFIs and punch items are readable by every signed-in
 * user and changed by site managers, the project manager and quantity surveyors. Crew sheets show minutes per worker,
 * so only those who run the site (and finance) see them; recording one needs SiteAccess.
 */
#[Route('/api/construction', name: 'api_construction_site_')]
#[IsGranted('ROLE_USER')]
final class SiteRecordsController extends ConstructionApiController
{
    public function __construct(
        private readonly SiteRecordsService $records,
        private readonly CrewTimeService $crewTime,
        private readonly RfiRepository $rfis,
        private readonly PunchItemRepository $punchItems,
        private readonly CrewTimesheetRepository $crewSheets,
        private readonly SiteAccess $siteAccess,
        private readonly ConstructionPresenter $presenter,
        private readonly WarrantyClaimRepository $warranty,
        private readonly SafetyPresenter $safetyPresenter,
    ) {
    }

    #[Route('/projects/{id<\d+>}/rfis', name: 'rfis_list', methods: ['GET'])]
    public function rfis(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $project = $this->project($id);
            $status = $this->status($request, Rfi::STATUSES);
            $canWrite = $this->records->canWrite($project, $user);

            return ['can_write' => $canWrite, 'items' => array_map(fn (Rfi $rfi): array => $this->presenter->rfi($rfi, $canWrite, $this->today()), $this->rfis->findForProject($project, $status))];
        });
    }

    #[Route('/projects/{id<\d+>}/rfis', name: 'rfis_create', methods: ['POST'])]
    public function raiseRfi(int $id, #[MapRequestPayload] RfiInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->rfi($this->records->raiseRfi($this->project($id), $input->toArray(), $user), true, $this->today()), JsonResponse::HTTP_CREATED);
    }

    #[Route('/rfis/{id<\d+>}/actions', name: 'rfis_progress', methods: ['POST'])]
    public function progressRfi(int $id, #[MapRequestPayload] RfiInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->rfi($this->records->progressRfi($this->found($this->rfis->find($id), 'RFI'), $input->toArray(), $user), true, $this->today()));
    }

    #[Route('/projects/{id<\d+>}/punch-items', name: 'punch_items_list', methods: ['GET'])]
    public function punchItems(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $project = $this->project($id);
            $status = $this->status($request, PunchItem::STATUSES);
            $canWrite = $this->records->canWrite($project, $user);

            return ['can_write' => $canWrite, 'items' => array_map(fn (PunchItem $item): array => $this->presenter->punchItem($item, $canWrite, $this->today()), $this->punchItems->findForProject($project, $status))];
        });
    }

    #[Route('/projects/{id<\d+>}/punch-items', name: 'punch_items_create', methods: ['POST'])]
    public function raisePunchItem(int $id, #[MapRequestPayload] PunchItemInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->punchItem($this->records->raisePunchItem($this->project($id), $input->toArray(), $user, $this->today()), true, $this->today()), JsonResponse::HTTP_CREATED);
    }

    #[Route('/punch-items/{id<\d+>}/actions', name: 'punch_items_progress', methods: ['POST'])]
    public function progressPunchItem(int $id, #[MapRequestPayload] PunchItemInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->punchItem($this->records->progressPunchItem($this->found($this->punchItems->find($id), 'Punch item'), $input->toArray(), $user), true, $this->today()));
    }

    #[Route('/projects/{id<\d+>}/crew-time', name: 'crew_time_list', methods: ['GET'])]
    public function crewSheets(int $id): Response
    {
        return $this->respond(function (User $user) use ($id): array {
            $project = $this->project($id);
            if (!$this->siteAccess->canManageSite($user, $project) && !$this->isGranted('ROLE_FINANCE')) {
                throw ConstructionRefused::forbidden('Crew sheets show time per worker: only site managers, the project manager and finance see them.');
            }

            return array_map($this->presenter->crewSheet(...), $this->crewSheets->findForProject($project));
        });
    }

    #[Route('/projects/{id<\d+>}/crew-time', name: 'crew_time_create', methods: ['POST'])]
    public function recordCrewTime(int $id, #[MapRequestPayload] CrewTimeInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->crewSheet($this->crewTime->record($this->project($id), $input->toArray(), $user, $this->today())), JsonResponse::HTTP_CREATED);
    }

    #[Route('/projects/{id<\d+>}/warranty-claims', name: 'warranty_list', methods: ['GET'])]
    public function warrantyClaims(int $id): Response
    {
        return $this->respond(function (User $user) use ($id): array {
            $project = $this->project($id);
            $canWrite = $this->records->canWrite($project, $user);

            return ['can_write' => $canWrite, 'items' => array_map(fn (WarrantyClaim $claim): array => $this->safetyPresenter->warranty($claim, $canWrite), $this->warranty->findBy(['project' => $project], ['number' => 'DESC']))];
        });
    }

    #[Route('/projects/{id<\d+>}/warranty-claims', name: 'warranty_create', methods: ['POST'])]
    public function raiseWarranty(int $id, #[MapRequestPayload] WarrantyClaimInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->safetyPresenter->warranty($this->records->raiseWarrantyClaim($this->project($id), $input->toArray(), $user), true), JsonResponse::HTTP_CREATED);
    }

    #[Route('/warranty-claims/{id<\d+>}/actions', name: 'warranty_progress', methods: ['POST'])]
    public function progressWarranty(int $id, #[MapRequestPayload] WarrantyClaimInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->safetyPresenter->warranty($this->records->progressWarrantyClaim($this->found($this->warranty->find($id), 'Warranty claim'), $input->toArray(), $user), true));
    }

    /** @param list<string> $allowed */
    private function status(Request $request, array $allowed): ?string
    {
        $status = $request->query->get('status');
        if ($status !== null && !in_array($status, $allowed, true)) {
            throw ConstructionRefused::invalid('Unknown status filter.');
        }

        return $status;
    }

    private function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today');
    }
}
