<?php

namespace App\Service\Construction;

use App\Entity\Project;
use App\Entity\SiteDiaryEntry;
use App\Entity\User;
use App\Repository\SiteDiaryEntryRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The daily site diary. Every signed-in user can read it (projects are open to all users); site managers and the
 * project manager write and sign it off. A day cannot be recorded in advance, and a signed-off entry is final.
 */
final class SiteDiaryService
{
    public function __construct(
        private readonly SiteDiaryEntryRepository $entries,
        private readonly SiteAccess $siteAccess,
        private readonly ContractService $contracts,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @param array<string, mixed> $input */
    public function create(Project $project, array $input, User $actor, \DateTimeImmutable $today): SiteDiaryEntry
    {
        $this->requireAccess($project, $actor);
        $date = $this->contracts->date($input['entry_date'] ?? null, 'Diary date');
        if ($date > $today) {
            throw ConstructionRefused::invalid('A diary entry cannot be recorded for a future day.');
        }
        if ($this->entries->findOneBy(['project' => $project, 'entryDate' => $date]) !== null) {
            throw new ConstructionRefused('This project already has a diary entry for that day.');
        }
        $entry = new SiteDiaryEntry($project, $date, $actor);
        $this->record($entry, $input);
        $this->entityManager->persist($entry);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('This project already has a diary entry for that day.');
        }

        return $entry;
    }

    /** @param array<string, mixed> $input */
    public function update(SiteDiaryEntry $entry, array $input, User $actor): SiteDiaryEntry
    {
        $this->requireAccess($entry->getProject(), $actor);
        $this->record($entry, $input);
        $this->entityManager->flush();

        return $entry;
    }

    public function signOff(SiteDiaryEntry $entry, User $actor): SiteDiaryEntry
    {
        $this->requireAccess($entry->getProject(), $actor);
        ConstructionRefused::guard(static fn (): SiteDiaryEntry => $entry->signOff($actor));
        $this->entityManager->flush();

        return $entry;
    }

    public function canWrite(Project $project, User $actor): bool
    {
        return $this->siteAccess->canManageSite($actor, $project);
    }

    /** @param array<string, mixed> $input */
    private function record(SiteDiaryEntry $entry, array $input): void
    {
        $workforce = [];
        $rows = $input['workforce'] ?? [];
        if (!is_array($rows)) {
            throw ConstructionRefused::invalid('Workforce must be a list of rows.');
        }
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['trade'] ?? null) || !is_int($row['headcount'] ?? null) || (isset($row['company']) && !is_string($row['company']))) {
                throw ConstructionRefused::invalid('Each workforce row needs a trade, an optional company and a whole-number headcount.');
            }
            $workforce[] = ['trade' => $row['trade'], 'company' => (string) ($row['company'] ?? ''), 'headcount' => $row['headcount']];
        }
        $sections = [];
        foreach (SiteDiaryEntry::TEXT_FIELDS as $name) {
            $value = $input[$name] ?? '';
            if (!is_string($value)) {
                throw ConstructionRefused::invalid(sprintf('%s must be text.', $name));
            }
            $sections[$name] = $value;
        }
        $weather = $input['weather'] ?? '';
        if (!is_string($weather)) {
            throw ConstructionRefused::invalid('Weather must be text.');
        }
        ConstructionRefused::guard(static fn (): SiteDiaryEntry => $entry->record($weather, $workforce, $sections));
    }

    private function requireAccess(Project $project, User $actor): void
    {
        if (!$this->siteAccess->canManageSite($actor, $project)) {
            throw ConstructionRefused::forbidden('Only a site manager or the project manager can write the site diary of this project.');
        }
    }
}
