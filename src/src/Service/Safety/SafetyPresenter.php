<?php

namespace App\Service\Safety;

use App\Entity\ChecklistTemplate;
use App\Entity\CorrectiveAction;
use App\Entity\Incident;
use App\Entity\Inspection;
use App\Entity\SafetyRecord;
use App\Entity\WarrantyClaim;
use App\Service\Construction\ConstructionMoney;

final class SafetyPresenter
{
    public function __construct(private readonly ConstructionMoney $money)
    {
    }

    public function record(SafetyRecord $record, \DateTimeImmutable $now): array
    {
        return [
            'id' => $record->getId(), 'project_id' => $record->getProject()->getId(), 'kind' => $record->getKind(), 'record_date' => $record->getRecordDate()->format('Y-m-d'),
            'subject' => $record->getSubject(), 'party' => $record->getParty(), 'attendees' => $record->getAttendees(), 'permit_type' => $record->getPermitType(),
            'location' => $record->getLocation(), 'valid_from' => $record->getValidFrom()?->format('Y-m-d\TH:i'), 'valid_until' => $record->getValidUntil()?->format('Y-m-d\TH:i'),
            'status' => $record->getStatus(), 'live' => $record->isLiveAt($now), 'closing_note' => $record->getClosingNote(),
            'recorded_by' => $record->getRecordedBy()->getUserIdentifier(), 'closed_by' => $record->getClosedBy()?->getUserIdentifier(),
        ];
    }

    /** @param list<CorrectiveAction> $actions */
    public function incident(Incident $incident, array $actions, \DateTimeImmutable $today): array
    {
        return [
            'id' => $incident->getId(), 'project_id' => $incident->getProject()->getId(), 'reference' => $incident->getReference(), 'kind' => $incident->getKind(),
            'severity' => $incident->getSeverity(), 'occurred_at' => $incident->getOccurredAt()->format('Y-m-d\TH:i'), 'location' => $incident->getLocation(),
            'description' => $incident->getDescription(), 'status' => $incident->getStatus(), 'root_cause' => $incident->getRootCause(), 'findings' => $incident->getFindings(),
            'reported_by' => $incident->getReportedBy()->getUserIdentifier(), 'closed_by' => $incident->getClosedBy()?->getUserIdentifier(),
            'actions' => array_map(fn (CorrectiveAction $action): array => $this->action($action, $today), $actions),
        ];
    }

    public function action(CorrectiveAction $action, \DateTimeImmutable $today): array
    {
        return [
            'id' => $action->getId(), 'project_id' => $action->getProject()->getId(), 'incident_id' => $action->getIncident()?->getId(), 'inspection_id' => $action->getInspection()?->getId(),
            'description' => $action->getDescription(), 'assignee_email' => $action->getAssignee()->getUserIdentifier(), 'assignee_id' => $action->getAssignee()->getId(),
            'due_date' => $action->getDueDate()->format('Y-m-d'), 'status' => $action->getStatus(), 'overdue' => $action->isOverdueOn($today), 'done_note' => $action->getDoneNote(),
        ];
    }

    public function template(ChecklistTemplate $template): array
    {
        return ['id' => $template->getId(), 'name' => $template->getName(), 'discipline' => $template->getDiscipline(), 'stage' => $template->getStage(), 'questions' => $template->getQuestions(), 'active' => $template->isActive()];
    }

    /** @param list<CorrectiveAction> $actions */
    public function inspection(Inspection $inspection, array $actions, \DateTimeImmutable $today): array
    {
        return [
            'id' => $inspection->getId(), 'project_id' => $inspection->getProject()->getId(), 'title' => $inspection->getTitle(), 'discipline' => $inspection->getDiscipline(),
            'location' => $inspection->getLocation(), 'inspection_date' => $inspection->getInspectionDate()->format('Y-m-d'), 'status' => $inspection->getStatus(),
            'answers' => $inspection->getAnswers(), 'failed' => $inspection->failedCount(), 'signed_by' => $inspection->getSignedBy(),
            'completed_at' => $inspection->getCompletedAt()?->format(\DateTimeInterface::ATOM), 'inspector' => $inspection->getInspector()->getUserIdentifier(),
            'actions' => array_map(fn (CorrectiveAction $action): array => $this->action($action, $today), $actions),
        ];
    }

    public function warranty(WarrantyClaim $claim, bool $canWrite): array
    {
        return [
            'id' => $claim->getId(), 'project_id' => $claim->getProject()->getId(), 'reference' => $claim->getReference(), 'reported_on' => $claim->getReportedOn()->format('Y-m-d'),
            'reported_by' => $claim->getReportedBy(), 'location' => $claim->getLocation(), 'description' => $claim->getDescription(),
            'supplier_id' => $claim->getResponsible()?->getId(), 'responsible' => $claim->getResponsible()?->getName() ?? 'Own team', 'status' => $claim->getStatus(),
            'resolution' => $claim->getResolution(), 'remedy_cost' => $claim->getRemedyCostMinor() !== null ? $this->money->format($claim->getRemedyCostMinor()) : null,
            'fixed_on' => $claim->getFixedOn()?->format('Y-m-d'), 'recorded_by' => $claim->getRecordedBy()->getUserIdentifier(), 'can_edit' => $canWrite,
        ];
    }
}
