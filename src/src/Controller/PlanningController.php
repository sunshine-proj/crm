<?php

namespace App\Controller;

use App\Entity\DelayEvent;
use App\Entity\ResourceBooking;
use App\Entity\ScheduleBaseline;
use App\Entity\User;
use App\Repository\DelayEventRepository;
use App\Repository\ResourceBookingRepository;
use App\Repository\ScheduleBaselineRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Planning\PlanningService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Planning: schedule with critical path, baselines, look-ahead, resource bookings and the delay register. Readable by
 * every signed-in user; writes are checked in PlanningService (site team, quantity surveyors for extensions of time).
 */
#[Route('/api/planning', name: 'api_planning_')]
#[IsGranted('ROLE_USER')]
final class PlanningController extends ConstructionApiController
{
    public function __construct(
        private readonly PlanningService $planning,
        private readonly ScheduleBaselineRepository $baselines,
        private readonly ResourceBookingRepository $bookings,
        private readonly DelayEventRepository $delays,
    ) {
    }

    #[Route('/projects/{id<\d+>}/schedule', name: 'schedule', methods: ['GET'])]
    public function schedule(int $id): Response
    {
        return $this->respond(function (User $user) use ($id): array {
            $project = $this->project($id);

            return $this->planning->schedule($project) + ['can_plan' => $this->planning->canPlan($project, $user), 'baselines' => array_map(static fn (ScheduleBaseline $baseline): array => ['id' => $baseline->getId(), 'name' => $baseline->getName(), 'captured_at' => $baseline->getCapturedAt()->format(\DateTimeInterface::ATOM), 'captured_by' => $baseline->getCapturedBy()->getUserIdentifier()], $this->baselines->findBy(['project' => $project], ['id' => 'DESC']))];
        });
    }

    #[Route('/projects/{id<\d+>}/baselines', name: 'baselines_create', methods: ['POST'])]
    public function captureBaseline(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => ['id' => $this->planning->captureBaseline($this->project($id), $this->body($request)['name'] ?? '', $user)->getId()], JsonResponse::HTTP_CREATED);
    }

    #[Route('/baselines/{id<\d+>}/variance', name: 'baselines_variance', methods: ['GET'])]
    public function variance(int $id): Response
    {
        return $this->respond(fn (): array => $this->planning->variance($this->found($this->baselines->find($id), 'Baseline')));
    }

    #[Route('/projects/{id<\d+>}/look-ahead', name: 'look_ahead', methods: ['GET'])]
    public function lookAhead(int $id, Request $request): Response
    {
        return $this->respond(fn (): array => $this->planning->lookAhead($this->project($id), $request->query->getInt('weeks', 3), new \DateTimeImmutable('today')));
    }

    #[Route('/resources', name: 'resources', methods: ['GET'])]
    public function resources(Request $request): Response
    {
        return $this->respond(function () use ($request): array {
            $from = $request->query->get('from');
            $date = is_string($from) && $from !== '' ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $from) ?: throw ConstructionRefused::invalid('From must be a date.')) : new \DateTimeImmutable('today');

            return $this->planning->resourceView($date, $request->query->getInt('weeks', 6));
        });
    }

    #[Route('/projects/{id<\d+>}/bookings', name: 'bookings_create', methods: ['POST'])]
    public function book(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => ['id' => $this->planning->book($this->project($id), $this->body($request), $user)->getId()], JsonResponse::HTTP_CREATED);
    }

    #[Route('/bookings/{id<\d+>}', name: 'bookings_delete', methods: ['DELETE'])]
    public function cancel(int $id): Response
    {
        return $this->respond(function (User $user) use ($id): JsonResponse {
            $this->planning->cancelBooking($this->found($this->bookings->find($id), 'Booking'), $user);

            return new JsonResponse(null, Response::HTTP_NO_CONTENT);
        });
    }

    #[Route('/projects/{id<\d+>}/delays', name: 'delays_list', methods: ['GET'])]
    public function delays(int $id): Response
    {
        return $this->respond(fn (): array => array_map($this->delay(...), $this->delays->findBy(['project' => $this->project($id)], ['number' => 'DESC'])));
    }

    #[Route('/projects/{id<\d+>}/delays', name: 'delays_create', methods: ['POST'])]
    public function recordDelay(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->delay($this->planning->recordDelay($this->project($id), $this->body($request), $user)), JsonResponse::HTTP_CREATED);
    }

    #[Route('/delays/{id<\d+>}/actions', name: 'delays_progress', methods: ['POST'])]
    public function progressDelay(int $id, Request $request): Response
    {
        return $this->respond(fn (User $user): array => $this->delay($this->planning->progressDelay($this->found($this->delays->find($id), 'Delay'), $this->body($request), $user)));
    }

    private function delay(DelayEvent $delay): array
    {
        return [
            'id' => $delay->getId(), 'reference' => $delay->getReference(), 'title' => $delay->getTitle(), 'cause' => $delay->getCause(),
            'start_date' => $delay->getStartDate()->format('Y-m-d'), 'end_date' => $delay->getEndDate()?->format('Y-m-d'), 'evidence' => $delay->getEvidence(),
            'days_claimed' => $delay->getDaysClaimed(), 'days_granted' => $delay->getDaysGranted(), 'status' => $delay->getStatus(),
            'change_order_id' => $delay->getChangeOrder()?->getId(), 'change_order_reference' => $delay->getChangeOrder()?->getReference(),
            'decision_note' => $delay->getDecisionNote(), 'recorded_by' => $delay->getRecordedBy()->getUserIdentifier(),
        ];
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        try {
            $body = json_decode($request->getContent() === '' ? '{}' : $request->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ConstructionRefused::invalid('The request body must be JSON.');
        }

        return is_array($body) ? $body : throw ConstructionRefused::invalid('The request body must be a JSON object.');
    }
}
