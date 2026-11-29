<?php

namespace App\Service;

use App\Entity\Client;
use App\Entity\Project;
use App\Repository\ConstructionContractRepository;
use App\Repository\ExpenseRepository;
use App\Repository\CrewTimesheetRepository;
use App\Repository\DelayEventRepository;
use App\Repository\DrawingRepository;
use App\Repository\IncidentRepository;
use App\Repository\SafetyRecordRepository;
use App\Repository\WarrantyClaimRepository;
use App\Repository\InspectionRepository;
use App\Repository\EquipmentUsageRepository;
use App\Repository\PunchItemRepository;
use App\Repository\RfiRepository;
use App\Repository\SiteDiaryEntryRepository;
use App\Repository\ProjectDocumentRepository;
use App\Repository\SalesDocumentRepository;
use App\Repository\TimeEntryRepository;

/**
 * Decides whether a client or project may be deleted. Deleting must never silently destroy or orphan
 * financial source data: time entries and uploaded documents would vanish through database cascades, and
 * expenses or sales documents would fail the delete with a foreign-key error. Construction records (contract and
 * everything hanging off it, site diary) are financial or site records and block the delete as well.
 */
final class RecordDeletionPolicy
{
    public function __construct(
        private readonly TimeEntryRepository $timeEntries,
        private readonly ExpenseRepository $expenses,
        private readonly ProjectDocumentRepository $documents,
        private readonly SalesDocumentRepository $salesDocuments,
        private readonly ConstructionContractRepository $constructionContracts,
        private readonly SiteDiaryEntryRepository $siteDiary,
        private readonly RfiRepository $rfis,
        private readonly PunchItemRepository $punchItems,
        private readonly CrewTimesheetRepository $crewSheets,
        private readonly SafetyRecordRepository $safetyRecords,
        private readonly IncidentRepository $incidents,
        private readonly InspectionRepository $inspections,
        private readonly WarrantyClaimRepository $warrantyClaims,
        private readonly EquipmentUsageRepository $equipmentUsage,
        private readonly DrawingRepository $drawings,
        private readonly DelayEventRepository $delays,
        private readonly \App\Repository\SalesChannelRepository $salesChannels,
        private readonly \App\Repository\CustomerRepository $onlineCustomers,
    ) {
    }

    /** @return list<string> what still depends on the project; empty when it may be deleted */
    public function projectBlockers(Project $project): array
    {
        return $this->describe([
            'time entries' => $this->timeEntries->count(['project' => $project]),
            'expenses' => $this->expenses->count(['project' => $project]),
            'documents' => $this->documents->count(['project' => $project]),
            // The contract anchors cost codes, change orders, payment applications and subcontracts.
            'construction contract' => $this->constructionContracts->count(['project' => $project]),
            'site diary entries' => $this->siteDiary->count(['project' => $project]),
            'RFIs' => $this->rfis->count(['project' => $project]),
            'punch items' => $this->punchItems->count(['project' => $project]),
            'crew sheets' => $this->crewSheets->count(['project' => $project]),
            'safety records' => $this->safetyRecords->count(['project' => $project]),
            'incidents' => $this->incidents->count(['project' => $project]),
            'inspections' => $this->inspections->count(['project' => $project]),
            'warranty claims' => $this->warrantyClaims->count(['project' => $project]),
            'equipment usage' => $this->equipmentUsage->count(['project' => $project]),
            'drawings' => $this->drawings->count(['project' => $project]),
            'delays' => $this->delays->count(['project' => $project]),
        ]);
    }

    /** @return list<string> what still depends on the client; empty when it may be deleted */
    public function clientBlockers(Client $client): array
    {
        // A sales channel bills its online orders to a client account.
        return $this->describe(['quotes or orders' => $this->salesDocuments->count(['client' => $client]), 'sales channels' => $this->salesChannels->count(['client' => $client]), 'online customer accounts' => $this->onlineCustomers->count(['client' => $client])]);
    }

    /**
     * @param array<string, int> $counts
     * @return list<string>
     */
    private function describe(array $counts): array
    {
        $blockers = [];
        foreach (array_filter($counts) as $label => $count) {
            $blockers[] = sprintf('%d %s', $count, $label);
        }

        return $blockers;
    }
}
