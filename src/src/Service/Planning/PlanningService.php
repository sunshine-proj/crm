<?php

namespace App\Service\Planning;

use App\Entity\ChangeOrder;
use App\Entity\DelayEvent;
use App\Entity\Equipment;
use App\Entity\Project;
use App\Entity\ResourceBooking;
use App\Entity\ScheduleBaseline;
use App\Entity\Task;
use App\Entity\TaskStatus;
use App\Entity\User;
use App\Repository\AuthorityApprovalRepository;
use App\Repository\ChangeOrderRepository;
use App\Repository\DelayEventRepository;
use App\Repository\EquipmentRepository;
use App\Repository\ProjectMilestoneRepository;
use App\Repository\ResourceBookingRepository;
use App\Repository\RfiRepository;
use App\Repository\SubmittalRepository;
use App\Repository\TaskDependencyRepository;
use App\Repository\TaskRepository;
use App\Repository\TimeEntryRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\ContractService;
use App\Service\Construction\SiteAccess;
use App\Service\Module\ModuleGate;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Project planning: the schedule with critical path and actual dates, baselines and their variance, the look-ahead
 * for site meetings, resource bookings across projects, and the delay register for extension-of-time claims.
 */
final class PlanningService
{
    public function __construct(
        private readonly TaskRepository $tasks,
        private readonly TaskDependencyRepository $dependencies,
        private readonly ProjectMilestoneRepository $milestones,
        private readonly TimeEntryRepository $timeEntries,
        private readonly ResourceBookingRepository $bookings,
        private readonly EquipmentRepository $equipment,
        private readonly DelayEventRepository $delays,
        private readonly ChangeOrderRepository $changeOrders,
        private readonly RfiRepository $rfis,
        private readonly SubmittalRepository $submittals,
        private readonly AuthorityApprovalRepository $approvals,
        private readonly CriticalPath $criticalPath,
        private readonly ContractService $contracts,
        private readonly SiteAccess $siteAccess,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function canPlan(Project $project, User $user): bool
    {
        return $this->siteAccess->canManageSite($user, $project) || $this->siteAccess->isQuantitySurveyor($user);
    }

    /** @return array<string, mixed> tasks with planned, critical-path and actual dates, plus milestones and links */
    public function schedule(Project $project): array
    {
        $tasks = array_values(array_filter($this->tasks->findBy(['project' => $project], ['startDatetime' => 'ASC', 'id' => 'ASC']), static fn (Task $task): bool => $task->getStatus() !== TaskStatus::Cancelled));
        $origin = null;
        foreach ($tasks as $task) {
            $start = $task->getStartDatetime()?->setTime(0, 0);
            $origin = $start !== null && ($origin === null || $start < $origin) ? $start : $origin;
        }
        $activities = [];
        $byId = [];
        foreach ($tasks as $task) {
            [$start, $finish] = [$task->getStartDatetime()?->setTime(0, 0), $task->getEndDatetime()?->setTime(0, 0)];
            if ($start === null || $finish === null || $origin === null) {
                continue;
            }
            $id = (int) $task->getId();
            $byId[$id] = $task;
            $activities[$id] = ['start' => (int) $origin->diff($start)->format('%r%a'), 'duration' => max(1, (int) $start->diff($finish)->format('%r%a') + 1)];
        }
        $links = [];
        foreach ($this->dependencies->findAll() as $dependency) {
            $from = (int) $dependency->getPredecessor()->getId();
            $to = (int) $dependency->getSuccessor()->getId();
            if (isset($byId[$from], $byId[$to])) {
                $links[] = [$from, $to];
            }
        }
        $path = $this->criticalPath->compute($activities, $links);
        $actual = $this->actualDates(array_keys($byId));
        $day = static fn (int $offset): string => $origin->modify(sprintf('%+d days', $offset))->format('Y-m-d');
        $rows = [];
        foreach ($byId as $id => $task) {
            $cpm = $path['activities'][$id] ?? null;
            $rows[] = [
                'task_id' => $id, 'title' => $task->getTitle(), 'status' => $task->getStatus()->value, 'assignee_email' => $task->getAssignee()?->getUserIdentifier(),
                'planned_start' => $task->getStartDatetime()?->format('Y-m-d'), 'planned_finish' => $task->getEndDatetime()?->format('Y-m-d'), 'duration_days' => $activities[$id]['duration'],
                'early_start' => $cpm !== null ? $day($cpm['early_start']) : null, 'early_finish' => $cpm !== null ? $day($cpm['early_finish']) : null,
                'late_start' => $cpm !== null ? $day($cpm['late_start']) : null, 'late_finish' => $cpm !== null ? $day($cpm['late_finish']) : null,
                'float_days' => $cpm['float'] ?? null, 'critical' => $cpm['critical'] ?? false,
                'actual_start' => $actual[$id]['start'] ?? null, 'actual_finish' => $task->getStatus() === TaskStatus::Done ? ($actual[$id]['finish'] ?? $task->getUpdatedAt()?->format('Y-m-d')) : null,
                'predecessors' => array_values(array_map(static fn (array $link): int => $link[0], array_filter($links, static fn (array $link): bool => $link[1] === $id))),
            ];
        }

        return [
            'project_id' => $project->getId(),
            'start' => $origin?->format('Y-m-d'),
            'finish' => $path !== null && $origin !== null ? $day($path['finish']) : null,
            'cycle' => $path === null && $activities !== [],
            'tasks' => $rows,
            'milestones' => array_map(static fn ($milestone): array => ['id' => $milestone->getId(), 'title' => $milestone->getTitle(), 'due_date' => $milestone->getDueDate()?->format('Y-m-d'), 'status' => $milestone->getStatus()], $this->milestones->findForProject((int) $project->getId())),
            'unscheduled' => count($tasks) - count($byId),
        ];
    }

    public function captureBaseline(Project $project, mixed $name, User $actor): ScheduleBaseline
    {
        $this->requirePlanner($project, $actor);
        $schedule = $this->schedule($project);
        $items = [
            ...array_map(static fn (array $task): array => ['type' => 'task', 'id' => $task['task_id'], 'title' => $task['title'], 'start' => $task['planned_start'], 'finish' => $task['planned_finish']], $schedule['tasks']),
            ...array_map(static fn (array $milestone): array => ['type' => 'milestone', 'id' => $milestone['id'], 'title' => $milestone['title'], 'start' => null, 'finish' => $milestone['due_date']], $schedule['milestones']),
        ];
        $baseline = ConstructionRefused::guard(static fn (): ScheduleBaseline => new ScheduleBaseline($project, (string) $name, $items, $actor));
        $this->entityManager->persist($baseline);
        $this->entityManager->flush();

        return $baseline;
    }

    /** @return list<array<string, mixed>> per baseline item: baseline and current dates and the slip in days (positive = later) */
    public function variance(ScheduleBaseline $baseline): array
    {
        $schedule = $this->schedule($baseline->getProject());
        $current = [];
        foreach ($schedule['tasks'] as $task) {
            $current['task:'.$task['task_id']] = ['start' => $task['planned_start'], 'finish' => $task['planned_finish'], 'actual_finish' => $task['actual_finish']];
        }
        foreach ($schedule['milestones'] as $milestone) {
            $current['milestone:'.$milestone['id']] = ['start' => null, 'finish' => $milestone['due_date'], 'actual_finish' => null];
        }
        $slip = static fn (?string $from, ?string $to): ?int => $from !== null && $to !== null ? (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a') : null;

        return array_map(static function (array $item) use ($current, $slip): array {
            $now = $current[$item['type'].':'.$item['id']] ?? null;

            return $item + [
                'current_start' => $now['start'] ?? null, 'current_finish' => $now['finish'] ?? null, 'actual_finish' => $now['actual_finish'] ?? null,
                'start_slip_days' => $slip($item['start'], $now['start'] ?? null), 'finish_slip_days' => $slip($item['finish'], $now['actual_finish'] ?? $now['finish'] ?? null),
                'removed' => $now === null,
            ];
        }, $baseline->getItems());
    }

    /** @return array<string, mixed> work starting or due in the next weeks and the open constraints to clear for it */
    public function lookAhead(Project $project, int $weeks, \DateTimeImmutable $today): array
    {
        if ($weeks < 2 || $weeks > 6) {
            throw ConstructionRefused::invalid('A look-ahead covers 2 to 6 weeks.');
        }
        $until = $today->modify(sprintf('+%d days', $weeks * 7 - 1));
        $within = static fn (?string $date): bool => $date !== null && $date >= $today->format('Y-m-d') && $date <= $until->format('Y-m-d');
        $schedule = $this->schedule($project);
        $tasks = array_values(array_filter($schedule['tasks'], static fn (array $task): bool => $task['status'] !== 'done' && ($within($task['planned_start']) || $within($task['planned_finish']) || ($task['planned_start'] !== null && $task['planned_start'] < $today->format('Y-m-d') && $task['actual_start'] === null))));
        $constraints = [];
        if ($this->modules->isEnabled('construction')) {
            foreach ($this->rfis->findForProject($project, 'open') as $rfi) {
                $constraints[] = ['type' => 'rfi', 'reference' => $rfi->getReference(), 'title' => $rfi->getSubject(), 'due_date' => $rfi->getDueDate()->format('Y-m-d'), 'overdue' => $rfi->isOverdueOn($today)];
            }
        }
        if ($this->modules->isEnabled('drawings')) {
            foreach ($this->submittals->findBy(['project' => $project, 'status' => ['submitted', 'revise_resubmit']]) as $submittal) {
                $constraints[] = ['type' => 'submittal', 'reference' => $submittal->getReference(), 'title' => $submittal->getTitle(), 'due_date' => $submittal->getDueDate()->format('Y-m-d'), 'overdue' => $submittal->getDueDate() < $today];
            }
            foreach ($this->approvals->findBy(['project' => $project, 'status' => 'pending']) as $approval) {
                $constraints[] = ['type' => 'authority', 'reference' => $approval->getReference() ?? $approval->getKind(), 'title' => $approval->getTitle(), 'due_date' => $approval->getDueDate()->format('Y-m-d'), 'overdue' => $approval->getDueDate() < $today];
            }
        }
        usort($constraints, static fn (array $a, array $b): int => [$a['due_date'], $a['reference']] <=> [$b['due_date'], $b['reference']]);

        return [
            'project_id' => $project->getId(), 'from' => $today->format('Y-m-d'), 'until' => $until->format('Y-m-d'), 'weeks' => $weeks,
            'tasks' => $tasks,
            'milestones' => array_values(array_filter($schedule['milestones'], static fn (array $milestone): bool => $milestone['status'] !== 'invoiced' && $milestone['status'] !== 'completed' && $within($milestone['due_date']))),
            'constraints' => $constraints,
        ];
    }

    /** @param array<string, mixed> $input week_start, trade+headcount or equipment_id, note */
    public function book(Project $project, array $input, User $actor): ResourceBooking
    {
        if (!$this->siteAccess->canManageSite($actor, $project)) {
            throw ConstructionRefused::forbidden('Only site managers and the project manager book resources for this project.');
        }
        $week = $this->contracts->date($input['week_start'] ?? null, 'Week start');
        $note = is_string($input['note'] ?? null) ? $input['note'] : null;
        if (isset($input['equipment_id'])) {
            $machine = $this->equipment->find((int) $input['equipment_id']);
            if (!$machine instanceof Equipment) {
                throw ConstructionRefused::invalid('Choose existing equipment.');
            }
            $booking = ConstructionRefused::guard(static fn (): ResourceBooking => ResourceBooking::machine($project, $week, $machine, $note, $actor));
        } else {
            $booking = ConstructionRefused::guard(static fn (): ResourceBooking => ResourceBooking::crew($project, $week, (string) ($input['trade'] ?? ''), (int) ($input['headcount'] ?? 0), $note, $actor));
        }
        $this->entityManager->persist($booking);
        $this->entityManager->flush();

        return $booking;
    }

    public function cancelBooking(ResourceBooking $booking, User $actor): void
    {
        if (!$this->siteAccess->canManageSite($actor, $booking->getProject())) {
            throw ConstructionRefused::forbidden('Only site managers and the project manager change bookings of this project.');
        }
        $this->entityManager->remove($booking);
        $this->entityManager->flush();
    }

    /** @return array<string, mixed> demand per trade and machine bookings per week across projects, with double bookings */
    public function resourceView(\DateTimeImmutable $from, int $weeks): array
    {
        if ($weeks < 1 || $weeks > 26) {
            throw ConstructionRefused::invalid('Show 1 to 26 weeks.');
        }
        $monday = $from->modify('monday this week')->setTime(0, 0);
        $until = $monday->modify(sprintf('+%d weeks', $weeks));
        $rows = $this->bookings->createQueryBuilder('booking')->andWhere('booking.weekStart >= :from')->andWhere('booking.weekStart < :until')
            ->setParameter('from', $monday, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)->setParameter('until', $until, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('booking.weekStart', 'ASC')->addOrderBy('booking.id', 'ASC')->getQuery()->getResult();
        $result = [];
        for ($week = $monday; $week < $until; $week = $week->modify('+1 week')) {
            $result[$week->format('Y-m-d')] = ['week_start' => $week->format('Y-m-d'), 'trades' => [], 'equipment' => [], 'conflicts' => []];
        }
        foreach ($rows as $booking) {
            $key = $booking->getWeekStart()->format('Y-m-d');
            $line = ['booking_id' => $booking->getId(), 'project_id' => $booking->getProject()->getId(), 'project_title' => $booking->getProject()->getTitle(), 'note' => $booking->getNote()];
            if ($booking->getEquipment() !== null) {
                $code = $booking->getEquipment()->getCode();
                $result[$key]['equipment'][$code][] = $line;
                if (count($result[$key]['equipment'][$code]) === 2) {
                    $result[$key]['conflicts'][] = $code;
                }
            } else {
                $trade = (string) $booking->getTrade();
                $result[$key]['trades'][$trade]['total'] = ($result[$key]['trades'][$trade]['total'] ?? 0) + $booking->getHeadcount();
                $result[$key]['trades'][$trade]['bookings'][] = $line + ['headcount' => $booking->getHeadcount()];
            }
        }

        return ['from' => $monday->format('Y-m-d'), 'weeks' => array_values($result)];
    }

    /** @param array<string, mixed> $input title, cause, start_date, evidence */
    public function recordDelay(Project $project, array $input, User $actor): DelayEvent
    {
        $this->requirePlanner($project, $actor);
        $delay = ConstructionRefused::guard(fn (): DelayEvent => new DelayEvent($project, $this->delays->nextNumber($project), (string) ($input['title'] ?? ''), (string) ($input['cause'] ?? ''), $this->contracts->date($input['start_date'] ?? null, 'Start date'), (string) ($input['evidence'] ?? ''), $actor));
        $this->entityManager->persist($delay);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another delay was numbered at the same time; please try again.');
        }

        return $delay;
    }

    /** @param array<string, mixed> $input action: claim (end_date, days_claimed) or decide (days_granted, note, change_order_id) */
    public function progressDelay(DelayEvent $delay, array $input, User $actor): DelayEvent
    {
        $project = $delay->getProject();
        if (($input['action'] ?? null) === 'decide') {
            if (!$this->siteAccess->isQuantitySurveyor($actor)) {
                throw ConstructionRefused::forbidden('Extensions of time are decided by a quantity surveyor.');
            }
            $changeOrder = null;
            if (isset($input['change_order_id'])) {
                $changeOrder = $this->changeOrders->find((int) $input['change_order_id']);
                if (!$changeOrder instanceof ChangeOrder) {
                    throw ConstructionRefused::invalid('Choose an existing change order.');
                }
            }
            ConstructionRefused::guard(static fn (): DelayEvent => $delay->decide((int) ($input['days_granted'] ?? -1), (string) ($input['note'] ?? ''), $changeOrder));
        } elseif (($input['action'] ?? null) === 'claim') {
            $this->requirePlanner($project, $actor);
            $end = $this->contracts->date($input['end_date'] ?? null, 'End date');
            ConstructionRefused::guard(static fn (): DelayEvent => $delay->claim($end, (int) ($input['days_claimed'] ?? -1)));
        } else {
            throw ConstructionRefused::invalid('Action must be claim or decide.');
        }
        $this->entityManager->flush();

        return $delay;
    }

    /**
     * @param list<int> $taskIds
     * @return array<int, array{start: string, finish: string}>
     */
    private function actualDates(array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $rows = $this->timeEntries->createQueryBuilder('entry')
            ->select('IDENTITY(entry.task) AS task_id', 'MIN(entry.workDate) AS first_day', 'MAX(entry.workDate) AS last_day')
            ->andWhere('IDENTITY(entry.task) IN (:tasks)')->setParameter('tasks', $taskIds)
            ->andWhere('entry.approvalStatus <> :rejected')->setParameter('rejected', 'rejected')
            ->groupBy('entry.task')->getQuery()->getArrayResult();
        $dates = [];
        foreach ($rows as $row) {
            $format = static fn (mixed $value): string => $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
            $dates[(int) $row['task_id']] = ['start' => $format($row['first_day']), 'finish' => $format($row['last_day'])];
        }

        return $dates;
    }

    private function requirePlanner(Project $project, User $actor): void
    {
        if (!$this->canPlan($project, $actor)) {
            throw ConstructionRefused::forbidden('Only the site team and quantity surveyors plan this project.');
        }
    }
}
