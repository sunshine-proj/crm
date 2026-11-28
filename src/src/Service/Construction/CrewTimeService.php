<?php

namespace App\Service\Construction;

use App\Dto\TimeEntryInput;
use App\Entity\CrewTimesheet;
use App\Entity\Project;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Time\TimeEntryRecorder;
use App\Service\Time\TimeEntryRejected;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Crew time: a site manager or the project manager records one day's hours for several workers at once. Each row
 * becomes a pending time entry built by TimeEntryRecorder in the worker's name (their cost rate, their own withdrawal
 * rights) and goes through the normal approval. All rows are saved or none.
 */
final class CrewTimeService
{
    public const MAX_ROWS = 50;

    public function __construct(
        private readonly TimeEntryRecorder $recorder,
        private readonly UserRepository $users,
        private readonly SiteAccess $siteAccess,
        private readonly ContractService $contracts,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(service: 'monolog.logger.audit')] private readonly LoggerInterface $auditLogger,
    ) {
    }

    /** @param array<string, mixed> $input work_date, description, billable, rows [{user_id, minutes, task_id?}] */
    public function record(Project $project, array $input, User $foreman, \DateTimeImmutable $today): CrewTimesheet
    {
        if (!$this->siteAccess->canManageSite($foreman, $project)) {
            throw ConstructionRefused::forbidden('Only a site manager or the project manager can record crew time on this project.');
        }
        $date = $this->contracts->date($input['work_date'] ?? null, 'Work date');
        if ($date > $today) {
            throw ConstructionRefused::invalid('Crew time cannot be recorded for a future day.');
        }
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        if ($description === '' || mb_strlen($description) > 255) {
            throw ConstructionRefused::invalid('Describe the work (up to 255 characters).');
        }
        $rows = $input['rows'] ?? null;
        if (!is_array($rows) || $rows === [] || count($rows) > self::MAX_ROWS) {
            throw ConstructionRefused::invalid(sprintf('Record between 1 and %d workers.', self::MAX_ROWS));
        }
        $entries = [];
        foreach (array_values($rows) as $index => $row) {
            $label = sprintf('Row %d: ', $index + 1);
            if (!is_array($row) || !is_int($row['user_id'] ?? null) || !is_int($row['minutes'] ?? null) || (isset($row['task_id']) && !is_int($row['task_id']))) {
                throw ConstructionRefused::invalid($label.'each row needs a user_id, whole minutes and an optional task_id.');
            }
            $worker = $this->users->find($row['user_id']);
            if (!$worker instanceof User) {
                throw ConstructionRefused::invalid($label.'worker not found.');
            }
            // A row's own task_id wins, including an explicit null (no task); otherwise the sheet's task applies.
            $taskId = array_key_exists('task_id', $row) ? $row['task_id'] : (is_int($input['task_id'] ?? null) ? $input['task_id'] : null);
            try {
                $entries[] = $this->recorder->build(new TimeEntryInput((int) $project->getId(), $taskId, $date->format('Y-m-d'), $row['minutes'], (bool) ($input['billable'] ?? false), $description), $worker);
            } catch (TimeEntryRejected $rejected) {
                throw new ConstructionRefused($label.$rejected->getMessage(), $rejected->status());
            }
        }
        $sheet = new CrewTimesheet($project, $date, $description, $foreman);
        $this->entityManager->wrapInTransaction(function () use ($entries, $sheet): void {
            foreach ($entries as $entry) {
                $this->entityManager->persist($entry);
            }
            $this->entityManager->persist($sheet);
            $this->entityManager->flush();
            $sheet->record($entries);
            $this->entityManager->flush();
        });
        $this->auditLogger->info('Crew time recorded.', ['crew_timesheet_id' => $sheet->getId(), 'project_id' => $project->getId(), 'entries' => count($entries), 'minutes' => array_sum(array_map(static fn (TimeEntry $entry): int => $entry->getDurationMinutes(), $entries)), 'actor' => $foreman->getUserIdentifier()]);

        return $sheet;
    }
}
