<?php

namespace App\Service\Safety;

use App\Entity\ChecklistTemplate;
use App\Entity\CorrectiveAction;
use App\Entity\Incident;
use App\Entity\Inspection;
use App\Entity\Project;
use App\Entity\PunchItem;
use App\Entity\SafetyRecord;
use App\Entity\User;
use App\Repository\ConstructionContractRepository;
use App\Repository\CorrectiveActionRepository;
use App\Repository\IncidentRepository;
use App\Repository\PunchItemRepository;
use App\Repository\UserRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\ContractService;
use App\Service\Construction\SiteAccess;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Health, safety and quality records of construction sites. Anyone may report an incident; safety officers
 * (ROLE_HSE) and whoever runs the site keep inductions, toolbox talks, permits, investigations, corrective actions and
 * inspections. Checklist templates are safety-officer master data.
 */
final class SafetyService
{
    public function __construct(
        private readonly IncidentRepository $incidents,
        private readonly CorrectiveActionRepository $actions,
        private readonly PunchItemRepository $punchItems,
        private readonly ConstructionContractRepository $contracts,
        private readonly UserRepository $users,
        private readonly ContractService $contractService,
        private readonly SiteAccess $siteAccess,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    public function isSafetyOfficer(User $user): bool
    {
        return in_array('ROLE_HSE', $this->roleHierarchy->getReachableRoleNames($user->getRoles()), true);
    }

    public function canWrite(Project $project, User $user): bool
    {
        return $this->isSafetyOfficer($user) || $this->siteAccess->canManageSite($user, $project);
    }

    /** @param array<string, mixed> $input kind and its fields */
    public function record(Project $project, array $input, User $actor): SafetyRecord
    {
        $this->requireWrite($project, $actor);
        $date = fn (string $field, string $label): \DateTimeImmutable => $this->contractService->date($input[$field] ?? null, $label);
        $record = ConstructionRefused::guard(fn (): SafetyRecord => match ($input['kind'] ?? null) {
            'induction' => SafetyRecord::induction($project, $date('record_date', 'Induction date'), (string) ($input['subject'] ?? ''), (string) ($input['party'] ?? ''), $actor),
            'toolbox_talk' => SafetyRecord::toolboxTalk($project, $date('record_date', 'Talk date'), (string) ($input['subject'] ?? ''), $this->strings($input['attendees'] ?? []), $actor),
            'permit' => SafetyRecord::permit($project, (string) ($input['permit_type'] ?? ''), (string) ($input['subject'] ?? ''), (string) ($input['location'] ?? ''), (string) ($input['party'] ?? ''), $this->moment($input['valid_from'] ?? null, 'Valid from'), $this->moment($input['valid_until'] ?? null, 'Valid until'), $actor),
            default => throw new \InvalidArgumentException('Kind must be induction, toolbox_talk or permit.'),
        });
        $this->entityManager->persist($record);
        $this->entityManager->flush();

        return $record;
    }

    public function closePermit(SafetyRecord $permit, string $outcome, string $note, User $actor): SafetyRecord
    {
        $this->requireWrite($permit->getProject(), $actor);
        ConstructionRefused::guard(static fn (): SafetyRecord => $permit->closePermit($outcome, $note, $actor));
        $this->entityManager->flush();

        return $permit;
    }

    /** @param array<string, mixed> $input kind, severity, occurred_at, location, description */
    public function report(Project $project, array $input, User $actor): Incident
    {
        $incident = ConstructionRefused::guard(fn (): Incident => new Incident($project, $this->incidents->nextNumber($project), (string) ($input['kind'] ?? ''), (string) ($input['severity'] ?? 'none'), $this->moment($input['occurred_at'] ?? null, 'Occurred at'), (string) ($input['location'] ?? ''), (string) ($input['description'] ?? ''), $actor));
        $this->entityManager->persist($incident);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another incident was numbered at the same time; please try again.');
        }
        $this->auditLogger->info('Site incident reported.', ['incident_id' => $incident->getId(), 'project_id' => $project->getId(), 'kind' => $incident->getKind(), 'severity' => $incident->getSeverity(), 'actor' => $actor->getUserIdentifier()]);

        return $incident;
    }

    /** @param array<string, mixed> $input action: investigate|close with root_cause, findings */
    public function progressIncident(Incident $incident, array $input, User $actor): Incident
    {
        $this->requireWrite($incident->getProject(), $actor);
        match ($input['action'] ?? null) {
            'investigate' => ConstructionRefused::guard(static fn (): Incident => $incident->investigate((string) ($input['root_cause'] ?? ''), (string) ($input['findings'] ?? ''))),
            'close' => ConstructionRefused::guard(fn (): Incident => $incident->close($actor, $this->actions->count(['incident' => $incident, 'status' => 'open']))),
            default => throw ConstructionRefused::invalid('Action must be investigate or close.'),
        };
        $this->entityManager->flush();

        return $incident;
    }

    /** @param array<string, mixed> $input description, assignee_id, due_date */
    public function addAction(Project $project, ?Incident $incident, ?Inspection $inspection, array $input, User $actor): CorrectiveAction
    {
        $this->requireWrite($project, $actor);
        if ($incident?->getStatus() === 'closed') {
            throw new ConstructionRefused('A closed incident takes no new actions.');
        }
        $assignee = is_int($input['assignee_id'] ?? null) ? $this->users->find($input['assignee_id']) : null;
        if (!$assignee instanceof User) {
            throw ConstructionRefused::invalid('Assign the action to a person.');
        }
        $action = ConstructionRefused::guard(fn (): CorrectiveAction => new CorrectiveAction($project, $incident, $inspection, (string) ($input['description'] ?? ''), $assignee, $this->contractService->date($input['due_date'] ?? null, 'Due date')));
        $this->entityManager->persist($action);
        $this->entityManager->flush();

        return $action;
    }

    public function completeAction(CorrectiveAction $action, string $note, User $actor): CorrectiveAction
    {
        if ($action->getAssignee()->getId() !== $actor->getId() && !$this->canWrite($action->getProject(), $actor)) {
            throw ConstructionRefused::forbidden('Only the assignee, safety officers or the site team can complete this action.');
        }
        ConstructionRefused::guard(static fn (): CorrectiveAction => $action->complete($note));
        $this->entityManager->flush();

        return $action;
    }

    /** @param array<string, mixed> $input name, discipline, stage, questions, active */
    public function saveTemplate(?ChecklistTemplate $template, array $input): ChecklistTemplate
    {
        $questions = $this->strings($input['questions'] ?? ($template?->getQuestions() ?? []));
        $fields = [(string) ($input['name'] ?? $template?->getName() ?? ''), (string) ($input['discipline'] ?? $template?->getDiscipline() ?? ''), (string) ($input['stage'] ?? $template?->getStage() ?? ''), $questions];
        if ($template === null) {
            $template = ConstructionRefused::guard(static fn (): ChecklistTemplate => new ChecklistTemplate(...$fields));
            $this->entityManager->persist($template);
        } else {
            ConstructionRefused::guard(static fn (): ChecklistTemplate => $template->define(...$fields));
        }
        if (isset($input['active'])) {
            $template->setActive((bool) $input['active']);
        }
        $this->entityManager->flush();

        return $template;
    }

    /** @param array<string, mixed> $input location, inspection_date */
    public function startInspection(Project $project, ChecklistTemplate $template, array $input, User $actor): Inspection
    {
        $this->requireWrite($project, $actor);
        if (!$template->isActive()) {
            throw new ConstructionRefused('This checklist is no longer in use.');
        }
        $inspection = ConstructionRefused::guard(fn (): Inspection => new Inspection($project, $template, (string) ($input['location'] ?? ''), $this->contractService->date($input['inspection_date'] ?? null, 'Inspection date'), $actor));
        $this->entityManager->persist($inspection);
        $this->entityManager->flush();

        return $inspection;
    }

    /**
     * Saves answers and, when signed_by is given, completes the inspection; with raise_defects, every failed check of a
     * completed inspection becomes an open punch item at the inspected location.
     *
     * @param array<string, mixed> $input answers [{index, result, note}], signed_by, raise_defects
     * @return array{inspection: Inspection, defects: list<PunchItem>}
     */
    public function answerInspection(Inspection $inspection, array $input, User $actor, \DateTimeImmutable $today): array
    {
        $project = $inspection->getProject();
        $this->requireWrite($project, $actor);
        $answers = [];
        foreach (is_array($input['answers'] ?? null) ? $input['answers'] : [] as $answer) {
            if (!is_array($answer) || !is_int($answer['index'] ?? null)) {
                throw ConstructionRefused::invalid('Each answer needs the question index.');
            }
            $answers[$answer['index']] = ['result' => (string) ($answer['result'] ?? ''), 'note' => (string) ($answer['note'] ?? '')];
        }
        $defects = [];
        $this->entityManager->wrapInTransaction(function () use ($inspection, $answers, $input, $actor, $project, $today, &$defects): void {
            ConstructionRefused::guard(static fn (): Inspection => $inspection->answer($answers));
            if (isset($input['signed_by'])) {
                ConstructionRefused::guard(static fn (): Inspection => $inspection->complete((string) $input['signed_by']));
                if (($input['raise_defects'] ?? false) === true) {
                    $completion = $this->contracts->findForProject($project)?->getPracticalCompletionDate();
                    $number = $this->punchItems->nextNumber($project);
                    foreach ($inspection->getAnswers() as $answer) {
                        if ($answer['result'] !== 'fail') {
                            continue;
                        }
                        $item = new PunchItem($project, $number++, $actor, $completion !== null && $completion <= $today);
                        $item->describe(mb_substr($answer['question'], 0, 255), sprintf('%s inspection "%s" on %s: %s', ucfirst($inspection->getDiscipline()), $inspection->getTitle(), $inspection->getInspectionDate()->format('Y-m-d'), $answer['note']), $inspection->getLocation(), null, null);
                        $this->entityManager->persist($item);
                        $defects[] = $item;
                    }
                }
            }
            $this->entityManager->flush();
        });

        return ['inspection' => $inspection, 'defects' => $defects];
    }

    private function requireWrite(Project $project, User $actor): void
    {
        if (!$this->canWrite($project, $actor)) {
            throw ConstructionRefused::forbidden('Only safety officers, site managers and the project manager keep safety and quality records on this project.');
        }
    }

    private function moment(mixed $value, string $label): \DateTimeImmutable
    {
        $moment = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr($value, 0, 16)) : false;
        if ($moment === false || strlen($value) < 16) {
            throw ConstructionRefused::invalid(sprintf('%s must be a date and time (YYYY-MM-DDTHH:MM).', $label));
        }

        return $moment;
    }

    /** @return list<string> */
    private function strings(mixed $values): array
    {
        if (!is_array($values) || array_filter($values, static fn (mixed $value): bool => !is_string($value)) !== []) {
            throw ConstructionRefused::invalid('Give a list of texts.');
        }

        return array_values($values);
    }
}
