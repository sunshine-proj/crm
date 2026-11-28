<?php

namespace App\Service\Construction;

use App\Entity\TimeEntry;
use App\Repository\TimeEntryRepository;
use App\Service\Module\ModuleGate;

/**
 * Payroll export of approved site time: one CSV line per worker and day with regular hours, overtime above the daily
 * threshold, the projects worked on and whether a site allowance (per diem) applies. Amounts for allowances are
 * left to the payroll system; this export only marks the days. Formula-like cells are quoted.
 */
final class PayrollExport
{
    public function __construct(
        private readonly TimeEntryRepository $timeEntries,
        private readonly ModuleGate $modules,
    ) {
    }

    /** @return array{csv: string, rows: int} */
    public function export(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if ($to < $from || $from->diff($to)->days > 62) {
            throw ConstructionRefused::invalid('Export a period of up to 62 days, ending on or after it starts.');
        }
        $threshold = 60 * (int) $this->modules->setting('construction', 'overtime_after_hours');
        $entries = $this->timeEntries->createQueryBuilder('entry')
            ->innerJoin('entry.user', 'user')->addSelect('user')->innerJoin('entry.project', 'project')->addSelect('project')
            ->andWhere('entry.approvalStatus = :approved')->setParameter('approved', 'approved')
            ->andWhere('entry.workDate >= :from')->andWhere('entry.workDate <= :to')
            ->setParameter('from', $from, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)->setParameter('to', $to, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->orderBy('user.email', 'ASC')->addOrderBy('entry.workDate', 'ASC')->getQuery()->getResult();
        $days = [];
        foreach ($entries as $entry) {
            /** @var TimeEntry $entry */
            $key = $entry->getUser()->getUserIdentifier().'|'.$entry->getWorkDate()->format('Y-m-d');
            $days[$key] ??= ['worker' => $entry->getUser()->getUserIdentifier(), 'date' => $entry->getWorkDate()->format('Y-m-d'), 'minutes' => 0, 'projects' => []];
            $days[$key]['minutes'] += $entry->getDurationMinutes();
            $days[$key]['projects'][$entry->getProject()->getTitle()] = true;
        }
        $hours = static fn (int $minutes): string => intdiv($minutes, 60).'.'.str_pad((string) intdiv(($minutes % 60) * 100, 60), 2, '0', STR_PAD_LEFT);
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Worker', 'Date', 'Hours', 'Regular hours', 'Overtime hours', 'Projects', 'Site allowance day'], escape: '');
        foreach ($days as $day) {
            $regular = min($day['minutes'], $threshold);
            $cells = [$day['worker'], $day['date'], $hours($day['minutes']), $hours($regular), $hours($day['minutes'] - $regular), implode('; ', array_keys($day['projects'])), 'yes'];
            fputcsv($handle, array_map(static fn (string $cell): string => $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$cell : $cell, $cells), escape: '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return ['csv' => $csv, 'rows' => count($days)];
    }
}
