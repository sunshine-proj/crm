<?php

namespace App\Controller;

use App\Dto\SafetyInput;
use App\Entity\ChecklistTemplate;
use App\Entity\CorrectiveAction;
use App\Entity\Incident;
use App\Entity\Inspection;
use App\Entity\SafetyRecord;
use App\Entity\User;
use App\Repository\ChecklistTemplateRepository;
use App\Repository\CorrectiveActionRepository;
use App\Repository\IncidentRepository;
use App\Repository\InspectionRepository;
use App\Repository\SafetyRecordRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Safety\SafetyPresenter;
use App\Service\Safety\SafetyReport;
use App\Service\Safety\SafetyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Health, safety and quality. Every signed-in user can read the records and report an incident; safety officers
 * (ROLE_HSE) and the site team keep the rest (SafetyService checks it); checklist templates are for safety officers.
 */
#[Route('/api/safety', name: 'api_safety_')]
final class SafetyController extends ConstructionApiController
{
    public function __construct(
        private readonly SafetyService $safety,
        private readonly SafetyReport $report,
        private readonly SafetyPresenter $presenter,
        private readonly SafetyRecordRepository $records,
        private readonly IncidentRepository $incidents,
        private readonly CorrectiveActionRepository $actions,
        private readonly ChecklistTemplateRepository $templates,
        private readonly InspectionRepository $inspections,
    ) {
    }

    #[Route('/projects/{id<\d+>}/records', name: 'records_list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function records(int $id, Request $request): Response
    {
        return $this->respond(function (User $user) use ($id, $request): array {
            $project = $this->project($id);
            $criteria = ['project' => $project];
            if (($kind = $request->query->get('kind')) !== null) {
                if (!in_array($kind, SafetyRecord::KINDS, true)) {
                    throw ConstructionRefused::invalid('Unknown record kind.');
                }
                $criteria['kind'] = $kind;
            }

            return ['can_write' => $this->safety->canWrite($project, $user), 'items' => array_map(fn (SafetyRecord $record): array => $this->presenter->record($record, $this->now()), $this->records->findBy($criteria, ['recordDate' => 'DESC', 'id' => 'DESC'], 300))];
        });
    }

    #[Route('/projects/{id<\d+>}/records', name: 'records_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function record(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->record($this->safety->record($this->project($id), $input->toArray(), $user), $this->now()), JsonResponse::HTTP_CREATED);
    }

    #[Route('/records/{id<\d+>}/close', name: 'permits_close', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function closePermit(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->record($this->safety->closePermit($this->found($this->records->find($id), 'Safety record'), (string) $input->outcome, (string) $input->note, $user), $this->now()));
    }

    #[Route('/projects/{id<\d+>}/incidents', name: 'incidents_list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function incidents(int $id): Response
    {
        return $this->respond(function (User $user) use ($id): array {
            $project = $this->project($id);

            return ['can_write' => $this->safety->canWrite($project, $user), 'items' => array_map(fn (Incident $incident): array => $this->presenter->incident($incident, $this->actions->findBy(['incident' => $incident], ['dueDate' => 'ASC']), $this->now()), $this->incidents->findBy(['project' => $project], ['number' => 'DESC']))];
        });
    }

    #[Route('/projects/{id<\d+>}/incidents', name: 'incidents_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function reportIncident(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->incident($this->safety->report($this->project($id), $input->toArray(), $user), [], $this->now()), JsonResponse::HTTP_CREATED);
    }

    #[Route('/incidents/{id<\d+>}/actions', name: 'incidents_progress', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function progressIncident(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(function (User $user) use ($id, $input): array {
            $incident = $this->found($this->incidents->find($id), 'Incident');
            if (($input->action ?? null) === 'add_action') {
                $this->safety->addAction($incident->getProject(), $incident, null, $input->toArray(), $user);
            } else {
                $this->safety->progressIncident($incident, $input->toArray(), $user);
            }

            return $this->presenter->incident($incident, $this->actions->findBy(['incident' => $incident], ['dueDate' => 'ASC']), $this->now());
        });
    }

    /** Open corrective actions assigned to the caller, across projects. */
    #[Route('/my-actions', name: 'actions_mine', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function myActions(): Response
    {
        return $this->respond(fn (User $user): array => array_map(fn (CorrectiveAction $action): array => $this->presenter->action($action, $this->now()), $this->actions->findBy(['assignee' => $user, 'status' => 'open'], ['dueDate' => 'ASC'])));
    }

    #[Route('/corrective-actions/{id<\d+>}/complete', name: 'actions_complete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function completeAction(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(fn (User $user): array => $this->presenter->action($this->safety->completeAction($this->found($this->actions->find($id), 'Corrective action'), (string) $input->note, $user), $this->now()));
    }

    #[Route('/templates', name: 'templates_list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function templates(Request $request): Response
    {
        return $this->respond(fn (): array => array_map($this->presenter->template(...), $this->templates->findBy($request->query->getBoolean('include_inactive') ? [] : ['active' => true], ['discipline' => 'ASC', 'name' => 'ASC'])));
    }

    #[Route('/templates', name: 'templates_create', methods: ['POST'])]
    #[IsGranted('ROLE_HSE')]
    public function createTemplate(#[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->template($this->safety->saveTemplate(null, $input->toArray())), JsonResponse::HTTP_CREATED);
    }

    #[Route('/templates/{id<\d+>}', name: 'templates_update', methods: ['PUT'])]
    #[IsGranted('ROLE_HSE')]
    public function updateTemplate(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(fn (): array => $this->presenter->template($this->safety->saveTemplate($this->found($this->templates->find($id), 'Checklist'), $input->toArray())));
    }

    #[Route('/projects/{id<\d+>}/inspections', name: 'inspections_list', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function inspections(int $id): Response
    {
        return $this->respond(function (User $user) use ($id): array {
            $project = $this->project($id);

            return ['can_write' => $this->safety->canWrite($project, $user), 'items' => array_map(fn (Inspection $inspection): array => $this->presenter->inspection($inspection, $this->actions->findBy(['inspection' => $inspection]), $this->now()), $this->inspections->findBy(['project' => $project], ['inspectionDate' => 'DESC', 'id' => 'DESC'], 200))];
        });
    }

    #[Route('/projects/{id<\d+>}/inspections', name: 'inspections_create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function startInspection(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(function (User $user) use ($id, $input): array {
            $template = $this->found($input->template_id !== null ? $this->templates->find($input->template_id) : null, 'Checklist');

            return $this->presenter->inspection($this->safety->startInspection($this->project($id), $template, $input->toArray(), $user), [], $this->now());
        }, JsonResponse::HTTP_CREATED);
    }

    #[Route('/inspections/{id<\d+>}', name: 'inspections_answer', methods: ['PUT'])]
    #[IsGranted('ROLE_USER')]
    public function answer(int $id, #[MapRequestPayload] SafetyInput $input): Response
    {
        return $this->respond(function (User $user) use ($id, $input): array {
            $inspection = $this->found($this->inspections->find($id), 'Inspection');
            if (($input->action ?? null) === 'add_action') {
                $this->safety->addAction($inspection->getProject(), null, $inspection, $input->toArray(), $user);
                $defects = [];
            } else {
                $defects = $this->safety->answerInspection($inspection, $input->toArray(), $user, $this->now())['defects'];
            }

            return $this->presenter->inspection($inspection, $this->actions->findBy(['inspection' => $inspection]), $this->now()) + ['raised_defects' => array_map(static fn ($item): string => $item->getReference(), $defects)];
        });
    }

    #[Route('/projects/{id<\d+>}/report', name: 'report', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function projectReport(int $id): Response
    {
        return $this->respond(fn (): array => $this->report->forProject($this->project($id), $this->now()));
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }
}
