<?php

namespace App\Service\Safety;

use App\Entity\Project;
use App\Repository\CorrectiveActionRepository;
use App\Repository\IncidentRepository;
use App\Repository\InspectionRepository;
use App\Repository\PunchItemRepository;
use App\Repository\SafetyRecordRepository;

/** Safety and quality figures of a project: incidents by kind and severity, overdue actions, inspections, live permits and open defects per subcontractor. */
final class SafetyReport
{
    public function __construct(
        private readonly IncidentRepository $incidents,
        private readonly CorrectiveActionRepository $actions,
        private readonly InspectionRepository $inspections,
        private readonly PunchItemRepository $punchItems,
        private readonly SafetyRecordRepository $records,
    ) {
    }

    /** @return array<string, mixed> */
    public function forProject(Project $project, \DateTimeImmutable $now): array
    {
        $incidents = $this->incidents->findBy(['project' => $project]);
        $byKind = [];
        $bySeverity = [];
        $open = 0;
        foreach ($incidents as $incident) {
            $byKind[$incident->getKind()] = ($byKind[$incident->getKind()] ?? 0) + 1;
            $bySeverity[$incident->getSeverity()] = ($bySeverity[$incident->getSeverity()] ?? 0) + 1;
            $open += $incident->getStatus() !== 'closed' ? 1 : 0;
        }
        $actions = $this->actions->findBy(['project' => $project, 'status' => 'open']);
        $inspections = $this->inspections->findBy(['project' => $project, 'status' => 'completed']);
        $defects = [];
        foreach ($this->punchItems->findBy(['project' => $project, 'status' => ['open', 'ready_for_inspection']]) as $item) {
            $name = $item->getResponsible()?->getName() ?? 'Own team';
            $defects[$name] ??= ['responsible' => $name, 'open' => 0, 'overdue' => 0];
            ++$defects[$name]['open'];
            $defects[$name]['overdue'] += $item->isOverdueOn($now) ? 1 : 0;
        }
        ksort($defects);
        $live = array_filter($this->records->findBy(['project' => $project, 'kind' => 'permit', 'status' => 'issued']), static fn ($permit): bool => $permit->isLiveAt($now));

        return [
            'project_id' => $project->getId(),
            'incidents' => ['total' => count($incidents), 'open' => $open, 'by_kind' => $byKind, 'by_severity' => $bySeverity],
            'corrective_actions' => ['open' => count($actions), 'overdue' => count(array_filter($actions, static fn ($action): bool => $action->isOverdueOn($now)))],
            'inspections' => ['completed' => count($inspections), 'failed_checks' => array_sum(array_map(static fn ($inspection): int => $inspection->failedCount(), $inspections))],
            'inductions' => $this->records->count(['project' => $project, 'kind' => 'induction']),
            'toolbox_talks' => $this->records->count(['project' => $project, 'kind' => 'toolbox_talk']),
            'live_permits' => count($live),
            'open_defects_by_responsible' => array_values($defects),
        ];
    }
}
