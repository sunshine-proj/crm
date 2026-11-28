<?php

namespace App\Service;

use App\Entity\Notification;
use App\Entity\Project;
use App\Entity\ProjectStatus;
use App\Entity\ReminderPreference;
use App\Entity\Task;
use App\Entity\TaskStatus;
use App\Entity\User;
use App\Repository\AcknowledgementRecipientRepository;
use App\Repository\DocumentRepository;
use App\Repository\AcknowledgementRequestRepository;
use App\Repository\ApprovalStepRepository;
use App\Repository\NotificationRepository;
use App\Repository\ProjectRepository;
use App\Repository\ReminderPreferenceRepository;
use App\Repository\AuthorityApprovalRepository;
use App\Repository\ContractBondRepository;
use App\Repository\CorrectiveActionRepository;
use App\Repository\SubmittalRepository;
use App\Repository\EquipmentRepository;
use App\Repository\PunchItemRepository;
use App\Repository\RfiRepository;
use App\Repository\SubcontractAgreementRepository;
use App\Repository\SubcontractorDocumentRepository;
use App\Repository\TaskRepository;
use App\Repository\UserRepository;
use App\Service\Module\ModuleGate;
use App\Service\Org\SubordinationService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Creates in-app reminders for due-soon and overdue tasks and projects, and escalates work that stays overdue to
 * the responsible manager (or to administrators). Idempotent: every notification has a deterministic dedupe key,
 * so running the scheduler repeatedly never repeats a reminder for the same deadline.
 *
 * Deadline rules follow the project-management overview: a task is due on its due date, or on its scheduled end
 * date when it has none; a project is due on its planned end date. Finished and cancelled work is ignored.
 * Open document approval steps with a due date follow the task lead time and escalate to the assignee's direct
 * superior in the organization structure (administrators when there is none). People who still owe an
 * acknowledgement of a request with a deadline are reminded the same way; escalation goes to their direct superior,
 * or to the request's sender when they have none. Registered documents with a review date remind their author with
 * the project lead time and escalate to the head of the owner unit.
 */
final class ReminderGenerator
{
    /** @var array<string, true> dedupe keys created in this run, per user id */
    private array $created = [];
    /** @var list<User>|null */
    private ?array $admins = null;
    /** @var array<int, ReminderPreference|null> */
    private array $preferences = [];

    public function __construct(
        private readonly TaskRepository $taskRepository,
        private readonly ProjectRepository $projectRepository,
        private readonly UserRepository $userRepository,
        private readonly ReminderPreferenceRepository $preferenceRepository,
        private readonly NotificationRepository $notificationRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly ApprovalStepRepository $approvalStepRepository,
        private readonly SubordinationService $subordination,
        private readonly AcknowledgementRequestRepository $acknowledgementRequestRepository,
        private readonly AcknowledgementRecipientRepository $acknowledgementRecipientRepository,
        private readonly DocumentRepository $documentRepository,
        private readonly ModuleGate $modules,
        private readonly SubcontractAgreementRepository $subcontracts,
        private readonly SubcontractorDocumentRepository $subcontractorDocuments,
        private readonly RfiRepository $rfis,
        private readonly PunchItemRepository $punchItems,
        private readonly EquipmentRepository $equipment,
        private readonly CorrectiveActionRepository $correctiveActions,
        private readonly AuthorityApprovalRepository $authorityApprovals,
        private readonly SubmittalRepository $submittals,
        private readonly ContractBondRepository $bonds,
    ) {
    }

    /** @return array{due_soon: int, overdue: int, escalations: int} number of notifications created */
    public function run(\DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0);
        $this->created = [];
        $counts = [Notification::DUE_SOON => 0, Notification::OVERDUE => 0, Notification::ESCALATION => 0];

        $projects = $this->modules->isEnabled('projects');
        foreach ($projects ? $this->taskRepository->findAll() : [] as $task) {
            if (in_array($task->getStatus(), [TaskStatus::Done, TaskStatus::Cancelled], true)) {
                continue;
            }
            $due = $task->getDueDate() ?? $task->getEndDatetime();
            $assignee = $task->getAssignee();
            if ($due === null || $assignee === null || !$this->modules->isAvailableTo('projects', $assignee)) {
                continue;
            }
            $this->remind($counts, $assignee, 'task', (int) $task->getId(), $task->getProject()?->getId(), sprintf('Task "%s"', $task->getTitle()), $due->setTime(0, 0), $today, 'lead_task', $task->getProject()?->getManager());
        }
        foreach ($projects ? $this->projectRepository->findAll() : [] as $project) {
            if (in_array($project->getStatus(), [ProjectStatus::Completed, ProjectStatus::Cancelled], true)) {
                continue;
            }
            $due = $project->getEndDate();
            $manager = $project->getManager();
            if ($due === null || $manager === null || !$this->modules->isAvailableTo('projects', $manager)) {
                continue;
            }
            $this->remind($counts, $manager, 'project', (int) $project->getId(), $project->getId(), sprintf('Project "%s"', $project->getTitle()), $due->setTime(0, 0), $today, 'lead_project', null);
        }
        if ($this->modules->isEnabled('construction')) {
            // Open RFIs remind whoever raised them and escalate to the project manager; punch items with a fix-by date likewise.
            foreach ($this->rfis->findOpen() as $rfi) {
                if ($this->modules->isAvailableTo('construction', $rfi->getRaisedBy())) {
                    $this->remind($counts, $rfi->getRaisedBy(), 'rfi', (int) $rfi->getId(), $rfi->getProject()->getId(), sprintf('Answer to %s "%s" from %s', $rfi->getReference(), $rfi->getSubject(), $rfi->getAddressedTo()), $rfi->getDueDate()->setTime(0, 0), $today, 'lead_task', $rfi->getProject()->getManager(), 'rfi:'.$rfi->getId());
                }
            }
            foreach ($this->punchItems->findBy(['status' => ['open', 'ready_for_inspection']], ['id' => 'ASC']) as $item) {
                if ($item->getDueDate() !== null && $this->modules->isAvailableTo('construction', $item->getRaisedBy())) {
                    $this->remind($counts, $item->getRaisedBy(), 'punch_item', (int) $item->getId(), $item->getProject()->getId(), sprintf('Fix of %s "%s" (%s)', $item->getReference(), $item->getTitle(), $item->getResponsible()?->getName() ?? 'own team'), $item->getDueDate()->setTime(0, 0), $today, 'lead_task', $item->getProject()->getManager(), 'punch_item:'.$item->getId());
                }
            }
            $this->remindBonds($counts, $today);
        }
        if ($this->modules->isEnabled('subcontracting')) {
            $this->remindCompliance($counts, $today);
        }
        if ($this->modules->isEnabled('equipment')) {
            $this->remindEquipment($counts, $today);
        }
        if ($this->modules->isEnabled('drawings')) {
            foreach ($this->authorityApprovals->findBy(['status' => 'pending'], ['id' => 'ASC']) as $approval) {
                if ($this->modules->isAvailableTo('drawings', $approval->getCreatedBy())) {
                    $this->remind($counts, $approval->getCreatedBy(), 'authority', (int) $approval->getId(), $approval->getProject()->getId(), sprintf('%s "%s" (%s)', $approval->getKind() === 'inspection' ? 'Authority inspection' : 'Decision on', $approval->getTitle(), $approval->getAuthority()), $approval->getDueDate()->setTime(0, 0), $today, 'lead_project', $approval->getProject()->getManager(), 'authority_approval:'.$approval->getId());
                }
            }
            foreach ($this->submittals->findBy(['status' => 'submitted'], ['id' => 'ASC']) as $submittal) {
                if ($this->modules->isAvailableTo('drawings', $submittal->getCreatedBy())) {
                    $this->remind($counts, $submittal->getCreatedBy(), 'submittal', (int) $submittal->getId(), $submittal->getProject()->getId(), sprintf('Review of %s rev %d "%s"', $submittal->getReference(), $submittal->getRevision(), $submittal->getTitle()), $submittal->getDueDate()->setTime(0, 0), $today, 'lead_task', $submittal->getProject()->getManager(), sprintf('submittal:%d:%d', $submittal->getId(), $submittal->getRevision()));
                }
            }
        }
        if ($this->modules->isEnabled('site_safety_quality')) {
            foreach ($this->correctiveActions->findBy(['status' => 'open'], ['id' => 'ASC']) as $action) {
                if ($this->modules->isAvailableTo('site_safety_quality', $action->getAssignee())) {
                    $this->remind($counts, $action->getAssignee(), 'safety_action', (int) $action->getId(), $action->getProject()->getId(), sprintf('Corrective action "%s"', mb_substr($action->getDescription(), 0, 80)), $action->getDueDate()->setTime(0, 0), $today, 'lead_task', $action->getProject()->getManager(), 'corrective_action:'.$action->getId());
                }
            }
        }
        if (!$this->modules->isEnabled('document_management')) {
            $this->entityManager->flush();

            return ['due_soon' => $counts[Notification::DUE_SOON], 'overdue' => $counts[Notification::OVERDUE], 'escalations' => $counts[Notification::ESCALATION]];
        }
        $chart = $this->subordination->chartOn($today);
        $verbs = ['review' => 'Review', 'approve' => 'Approval', 'sign' => 'Signature', 'consult' => 'Requested review'];
        foreach ($this->approvalStepRepository->findOpenWithDueDate() as $step) {
            $document = $step->getStage()->getRoute()->getDocument();
            $label = sprintf('%s of "%s"', $verbs[$step->getKind()] ?? 'Approval', $document->getTitle());
            $this->remind($counts, $step->getAssignee(), 'document', (int) $document->getId(), null, $label, $step->getDueOn()->setTime(0, 0), $today, 'lead_task', $chart->directSuperior($step->getAssignee()), 'approval_step:'.$step->getId());
        }
        $requests = $this->acknowledgementRequestRepository->findOpenWithDueDate();
        foreach ($this->acknowledgementRecipientRepository->findForRequests($requests) as $recipients) {
            foreach ($recipients as $recipient) {
                if (!$recipient->isOpen()) {
                    continue;
                }
                $request = $recipient->getRequest();
                $document = $request->getDocument();
                $this->remind($counts, $recipient->getUser(), 'document', (int) $document->getId(), null, sprintf('Acknowledgement of "%s"', $document->getTitle()), $request->getDueOn()->setTime(0, 0), $today, 'lead_task', $chart->directSuperior($recipient->getUser()) ?? $request->getSender(), 'ack_recipient:'.$recipient->getId());
            }
        }
        foreach ($this->documentRepository->findWithReviewDate() as $document) {
            $unitHead = $document->getOwnerUnit() !== null ? $chart->headOf((int) $document->getOwnerUnit()->getId()) : null;
            $this->remind($counts, $document->getAuthor(), 'document', (int) $document->getId(), null, sprintf('Review of "%s"', $document->getTitle()), $document->getReviewOn()->setTime(0, 0), $today, 'lead_project', $unitHead, 'document_review:'.$document->getId());
        }
        $this->entityManager->flush();

        return ['due_soon' => $counts[Notification::DUE_SOON], 'overdue' => $counts[Notification::OVERDUE], 'escalations' => $counts[Notification::ESCALATION]];
    }

    /** @param array<string, int> $counts */
    private function remind(array &$counts, User $owner, string $type, int $id, ?int $projectId, string $label, \DateTimeImmutable $due, \DateTimeImmutable $today, string $leadKind, ?User $escalateTo, ?string $dedupeSubject = null): void
    {
        $subject = $dedupeSubject ?? $type.':'.$id;
        $preference = $this->preference($owner);
        $enabled = $preference?->isEnabled() ?? true;
        $lead = $leadKind === 'lead_task'
            ? ($preference?->getTaskLeadDays() ?? ReminderPreference::DEFAULT_TASK_LEAD_DAYS)
            : ($preference?->getProjectLeadDays() ?? ReminderPreference::DEFAULT_PROJECT_LEAD_DAYS);
        $daysUntilDue = (int) $today->diff($due)->format('%r%a');
        $dueText = $due->format('Y-m-d');

        if ($daysUntilDue >= 0 && $daysUntilDue <= $lead && $enabled) {
            $when = $daysUntilDue === 0 ? 'today' : sprintf('in %d day%s', $daysUntilDue, $daysUntilDue === 1 ? '' : 's');
            $this->notify($counts, $owner, Notification::DUE_SOON, $type, $id, $projectId, sprintf('%s is due %s (%s).', $label, $when, $dueText), sprintf('%s:soon:%s', $subject, $dueText));
        }
        if ($daysUntilDue >= 0) {
            return;
        }
        $overdueDays = -$daysUntilDue;
        if ($enabled) {
            $this->notify($counts, $owner, Notification::OVERDUE, $type, $id, $projectId, sprintf('%s is overdue since %s.', $label, $dueText), sprintf('%s:overdue:%s', $subject, $dueText));
        }
        $escalateAfter = $preference?->getEscalateAfterDays() ?? ReminderPreference::DEFAULT_ESCALATE_AFTER_DAYS;
        if ($escalateAfter < 1 || $overdueDays < $escalateAfter) {
            return;
        }
        $recipients = $escalateTo !== null && $escalateTo->getId() !== $owner->getId() ? [$escalateTo] : $this->admins();
        foreach ($recipients as $recipient) {
            if ($recipient->getId() === $owner->getId() || !($this->preference($recipient)?->isEnabled() ?? true)) {
                continue;
            }
            $this->notify($counts, $recipient, Notification::ESCALATION, $type, $id, $projectId, sprintf('Escalation: %s assigned to %s has been overdue for %d days (due %s).', $label, $owner->getUserIdentifier(), $overdueDays, $dueText), sprintf('%s:escalation:%s', $subject, $dueText));
        }
    }

    /** @param array<string, int> $counts */
    private function notify(array &$counts, User $user, string $kind, string $type, int $id, ?int $projectId, string $message, string $dedupeKey): void
    {
        // Never notify about work in a module the recipient's role cannot open (for example an escalation).
        $module = $type === 'document' ? 'document_management' : 'projects';
        if (!$this->modules->isAvailableTo($module, $user)) {
            return;
        }
        $local = $user->getId().'|'.$dedupeKey;
        if (isset($this->created[$local]) || $this->notificationRepository->exists($user, $dedupeKey)) {
            return;
        }
        $this->created[$local] = true;
        $this->entityManager->persist(new Notification($user, $kind, $type, $id, $projectId, $message, $dedupeKey));
        ++$counts[$kind];
    }

    private function preference(User $user): ?ReminderPreference
    {
        $id = (int) $user->getId();
        if (!array_key_exists($id, $this->preferences)) {
            $this->preferences[$id] = $this->preferenceRepository->findForUser($user);
        }

        return $this->preferences[$id];
    }

    /**
     * Required compliance documents of active subcontracts that expire within the module's warning window (or have
     * expired): the quantity surveyor who created the subcontract is told once per document and state.
     *
     * @param array<string, int> $counts
     */
    private function remindCompliance(array &$counts, \DateTimeImmutable $today): void
    {
        $window = (int) $this->modules->setting('subcontracting', 'compliance_warning_days');
        foreach ($this->subcontracts->findBy(['status' => 'active'], ['id' => 'ASC']) as $agreement) {
            $owner = $agreement->getCreatedBy();
            if (!$this->modules->isAvailableTo('subcontracting', $owner) || !($this->preference($owner)?->isEnabled() ?? true)) {
                continue;
            }
            $latest = $this->subcontractorDocuments->latestByKind($agreement->getSupplier());
            foreach ($agreement->getRequiredDocuments() as $kind) {
                $document = $latest[$kind] ?? null;
                if ($document === null) {
                    continue;
                }
                $days = (int) $today->diff($document->getValidUntil()->setTime(0, 0))->format('%r%a');
                $label = sprintf('%s of %s (%s, %s)', str_replace('_', ' ', ucfirst($kind)), $agreement->getSupplier()->getName(), $document->getReference(), $agreement->getReference());
                $until = $document->getValidUntil()->format('Y-m-d');
                if ($days < 0) {
                    $this->notify($counts, $owner, Notification::OVERDUE, 'subcontract', (int) $agreement->getId(), $agreement->getProject()->getId(), sprintf('%s expired on %s; claims are blocked until it is renewed.', $label, $until), sprintf('compliance:%d:%d:expired', $agreement->getId(), $document->getId()));
                } elseif ($days <= $window) {
                    $this->notify($counts, $owner, Notification::DUE_SOON, 'subcontract', (int) $agreement->getId(), $agreement->getProject()->getId(), sprintf('%s expires on %s.', $label, $until), sprintf('compliance:%d:%d:soon', $agreement->getId(), $document->getId()));
                }
            }
        }
    }

    /**
     * Bonds the client still holds that expire within the construction warning window, or have expired: whoever
     * recorded the bond is told once per bond and state, so it can be extended or returned in time.
     *
     * @param array<string, int> $counts
     */
    private function remindBonds(array &$counts, \DateTimeImmutable $today): void
    {
        $window = (int) $this->modules->setting('construction', 'bond_warning_days');
        foreach ($this->bonds->findBy(['status' => 'held'], ['id' => 'ASC']) as $bond) {
            $owner = $bond->getRecordedBy();
            if (!$this->modules->isAvailableTo('construction', $owner) || !($this->preference($owner)?->isEnabled() ?? true)) {
                continue;
            }
            $days = (int) $today->diff($bond->getExpiresOn()->setTime(0, 0))->format('%r%a');
            $label = sprintf('%s %s (%s)', match ($bond->getKind()) {
                'bid' => 'Bid bond', 'performance' => 'Performance bond', 'advance_payment' => 'Advance payment guarantee', default => 'Retention bond',
            }, $bond->getReference(), $bond->getIssuer());
            $until = $bond->getExpiresOn()->format('Y-m-d');
            $projectId = $bond->getProject()->getId();
            if ($days < 0) {
                $this->notify($counts, $owner, Notification::OVERDUE, 'contract_bond', (int) $bond->getId(), $projectId, sprintf('%s expired on %s and is still recorded as held.', $label, $until), sprintf('bond:%d:expired', $bond->getId()));
            } elseif ($days <= $window) {
                $this->notify($counts, $owner, Notification::DUE_SOON, 'contract_bond', (int) $bond->getId(), $projectId, sprintf('%s expires on %s.', $label, $until), sprintf('bond:%d:soon', $bond->getId()));
            }
        }
    }

    /**
     * Service dates, inspection expiry and planned off-hire dates of equipment, sent to the person responsible for the
     * machine within the module's reminder window and again once the date has passed (once per date and state).
     *
     * @param array<string, int> $counts
     */
    private function remindEquipment(array &$counts, \DateTimeImmutable $today): void
    {
        $window = (int) $this->modules->setting('equipment', 'reminder_days');
        foreach ($this->equipment->findBy(['retired' => false], ['id' => 'ASC']) as $machine) {
            $owner = $machine->getResponsible();
            if ($owner === null || !$this->modules->isAvailableTo('equipment', $owner) || !($this->preference($owner)?->isEnabled() ?? true)) {
                continue;
            }
            $dates = ['service' => [$machine->getNextServiceDate(), 'Service'], 'inspection' => [$machine->getInspectionValidUntil(), 'Inspection certificate']];
            if ($machine->isOnHire()) {
                $dates['off_hire'] = [$machine->getPlannedOffHireDate(), 'Planned off-hire'];
            }
            foreach ($dates as $key => [$date, $label]) {
                if ($date === null) {
                    continue;
                }
                $days = (int) $today->diff($date->setTime(0, 0))->format('%r%a');
                $what = sprintf('%s of %s %s', $label, $machine->getCode(), $machine->getName());
                $day = $date->format('Y-m-d');
                if ($days < 0) {
                    $message = $key === 'off_hire' ? sprintf('%s was due on %s; the machine is still on hire.', $what, $day) : sprintf('%s was due on %s.', $what, $day);
                    $this->notify($counts, $owner, Notification::OVERDUE, 'equipment', (int) $machine->getId(), $machine->getCurrentProject()?->getId(), $message, sprintf('equipment:%d:%s:%s:overdue', $machine->getId(), $key, $day));
                } elseif ($days <= $window) {
                    $this->notify($counts, $owner, Notification::DUE_SOON, 'equipment', (int) $machine->getId(), $machine->getCurrentProject()?->getId(), sprintf('%s is due on %s.', $what, $day), sprintf('equipment:%d:%s:%s:soon', $machine->getId(), $key, $day));
                }
            }
        }
    }

    /** @return list<User> */
    private function admins(): array
    {
        return $this->admins ??= array_values(array_filter($this->userRepository->findAll(), static fn (User $user): bool => in_array('ROLE_ADMIN', $user->getRoles(), true)));
    }
}
