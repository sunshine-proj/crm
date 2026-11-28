<?php

namespace App\Service\Drawings;

use App\Entity\AuthorityApproval;
use App\Entity\Drawing;
use App\Entity\DrawingRevision;
use App\Entity\Inspection;
use App\Entity\Project;
use App\Entity\PunchItem;
use App\Entity\SiteDiaryEntry;
use App\Entity\SiteFile;
use App\Entity\Submittal;
use App\Entity\Supplier;
use App\Entity\Transmittal;
use App\Entity\User;
use App\Repository\DrawingRepository;
use App\Repository\DrawingRevisionRepository;
use App\Repository\InspectionRepository;
use App\Repository\PunchItemRepository;
use App\Repository\SiteDiaryEntryRepository;
use App\Repository\SiteFileRepository;
use App\Repository\SubmittalRepository;
use App\Repository\SupplierRepository;
use App\Repository\TransmittalRepository;
use App\Repository\WarrantyClaimRepository;
use App\Service\Construction\ConstructionRefused;
use App\Service\Construction\ContractService;
use App\Service\Construction\SiteAccess;
use App\Service\Construction\SiteRecordsService;
use App\Service\Dms\DmsFileStorage;
use App\Service\Dms\ScannerUnavailable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Drawings and site files of a construction project: the drawing register with revisions, transmittals, authority
 * permits and inspections, submittals, site photos and the handover package. Files go through DmsFileStorage
 * (type detection, SHA-256, virus scan). Everyone may read; the site team and quantity surveyors write.
 */
final class DrawingService
{
    public function __construct(
        private readonly DmsFileStorage $storage,
        private readonly SiteFileRepository $files,
        private readonly DrawingRepository $drawings,
        private readonly DrawingRevisionRepository $revisions,
        private readonly TransmittalRepository $transmittals,
        private readonly SubmittalRepository $submittals,
        private readonly SupplierRepository $suppliers,
        private readonly SiteDiaryEntryRepository $diary,
        private readonly PunchItemRepository $punchItems,
        private readonly WarrantyClaimRepository $warranty,
        private readonly InspectionRepository $inspections,
        private readonly SiteRecordsService $records,
        private readonly SiteAccess $siteAccess,
        private readonly ContractService $contracts,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function canWrite(Project $project, User $user): bool
    {
        return $this->records->canWrite($project, $user);
    }

    /** @param array<string, mixed> $input number, title, discipline */
    public function saveDrawing(Project $project, ?Drawing $drawing, array $input, User $actor): Drawing
    {
        $this->requireWrite($project, $actor);
        $fields = [(string) ($input['number'] ?? $drawing?->getNumber() ?? ''), (string) ($input['title'] ?? $drawing?->getTitle() ?? ''), (string) ($input['discipline'] ?? $drawing?->getDiscipline() ?? '')];
        if ($drawing === null) {
            $drawing = ConstructionRefused::guard(static fn (): Drawing => new Drawing($project, ...$fields));
            $this->entityManager->persist($drawing);
        } else {
            ConstructionRefused::guard(static fn (): Drawing => $drawing->describe(...$fields));
        }
        $existing = $this->drawings->findOneBy(['project' => $project, 'number' => $drawing->getNumber()]);
        if ($existing !== null && $existing !== $drawing) {
            throw new ConstructionRefused('Another drawing of this project already has this number.');
        }
        $this->entityManager->flush();

        return $drawing;
    }

    /** @param array<string, mixed> $fields revision, status, issued_on, note */
    public function addRevision(Drawing $drawing, ?UploadedFile $upload, array $fields, User $actor): DrawingRevision
    {
        $project = $drawing->getProject();
        $this->requireWrite($project, $actor);
        $code = trim((string) ($fields['revision'] ?? ''));
        if ($this->revisions->findOneBy(['drawing' => $drawing, 'revision' => $code]) !== null) {
            throw new ConstructionRefused('This drawing already has that revision.');
        }
        $issuedOn = $this->contracts->date($fields['issued_on'] ?? null, 'Issued on');
        $file = $this->store($project, 'drawing', $upload, $actor);
        try {
            $revision = ConstructionRefused::guard(static fn (): DrawingRevision => new DrawingRevision($drawing, $code, (string) ($fields['status'] ?? ''), $file, $issuedOn, (string) ($fields['note'] ?? ''), $actor));
            $this->entityManager->wrapInTransaction(function () use ($revision, $drawing): void {
                $this->entityManager->persist($revision);
                $this->entityManager->flush();
                $drawing->makeCurrent($revision);
                $this->entityManager->flush();
            });
        } catch (\Throwable $exception) {
            $this->storage->delete($file->getStoredName());
            throw $exception;
        }

        return $revision;
    }

    /** @param array<string, mixed> $input recipient, purpose, sent_on, revision_ids */
    public function transmit(Project $project, array $input, User $actor): Transmittal
    {
        $this->requireWrite($project, $actor);
        $revisions = [];
        foreach (is_array($input['revision_ids'] ?? null) ? $input['revision_ids'] : [] as $id) {
            $revision = is_int($id) ? $this->revisions->find($id) : null;
            if (!$revision instanceof DrawingRevision) {
                throw ConstructionRefused::invalid('Choose existing drawing revisions.');
            }
            $revisions[$id] = $revision;
        }
        $transmittal = ConstructionRefused::guard(fn (): Transmittal => new Transmittal($project, $this->transmittals->nextNumber($project), (string) ($input['recipient'] ?? ''), (string) ($input['purpose'] ?? ''), $this->contracts->date($input['sent_on'] ?? null, 'Sent on'), array_values($revisions), $actor));

        return $this->persistNumbered($transmittal);
    }

    public function acknowledge(Transmittal $transmittal, mixed $on, mixed $by, User $actor): Transmittal
    {
        $this->requireWrite($transmittal->getProject(), $actor);
        $date = $this->contracts->date($on, 'Acknowledged on');
        ConstructionRefused::guard(static fn (): Transmittal => $transmittal->acknowledge($date, (string) $by));
        $this->entityManager->flush();

        return $transmittal;
    }

    /** @param array<string, mixed> $input kind, title, authority, reference, due_date */
    public function recordApproval(Project $project, array $input, User $actor): AuthorityApproval
    {
        $this->requireWrite($project, $actor);
        $approval = ConstructionRefused::guard(fn (): AuthorityApproval => new AuthorityApproval($project, (string) ($input['kind'] ?? ''), (string) ($input['title'] ?? ''), (string) ($input['authority'] ?? ''), is_string($input['reference'] ?? null) ? $input['reference'] : null, $this->contracts->date($input['due_date'] ?? null, 'Due date'), $actor));
        $this->entityManager->persist($approval);
        $this->entityManager->flush();

        return $approval;
    }

    /** @param array<string, mixed> $input outcome, decided_on, note */
    public function decideApproval(AuthorityApproval $approval, array $input, User $actor): AuthorityApproval
    {
        $this->requireWrite($approval->getProject(), $actor);
        $on = $this->contracts->date($input['decided_on'] ?? null, 'Decided on');
        ConstructionRefused::guard(static fn (): AuthorityApproval => $approval->decide((string) ($input['outcome'] ?? ''), $on, (string) ($input['note'] ?? '')));
        $this->entityManager->flush();

        return $approval;
    }

    /** @param array<string, mixed> $input title, kind, supplier_id, due_date */
    public function submit(Project $project, array $input, User $actor): Submittal
    {
        $this->requireWrite($project, $actor);
        $supplier = null;
        if (isset($input['supplier_id'])) {
            $supplier = $this->suppliers->find((int) $input['supplier_id']);
            if (!$supplier instanceof Supplier) {
                throw ConstructionRefused::invalid('Choose an existing supplier.');
            }
        }
        $submittal = ConstructionRefused::guard(fn (): Submittal => new Submittal($project, $this->submittals->nextNumber($project), (string) ($input['title'] ?? ''), (string) ($input['kind'] ?? ''), $supplier, $this->contracts->date($input['due_date'] ?? null, 'Review due'), $actor));

        return $this->persistNumbered($submittal);
    }

    public function attachSubmittalFile(Submittal $submittal, ?UploadedFile $upload, User $actor): Submittal
    {
        $this->requireWrite($submittal->getProject(), $actor);
        if ($submittal->getStatus() !== 'submitted') {
            throw new ConstructionRefused('Files are attached to a submitted revision only.');
        }
        $file = $this->store($submittal->getProject(), 'submittal', $upload, $actor);
        ConstructionRefused::guard(static fn (): Submittal => $submittal->attach($file));
        $this->entityManager->flush();

        return $submittal;
    }

    /** @param array<string, mixed> $input action: review|resubmit with status, comment, due_date */
    public function progressSubmittal(Submittal $submittal, array $input, User $actor): Submittal
    {
        $this->requireWrite($submittal->getProject(), $actor);
        match ($input['action'] ?? null) {
            'review' => ConstructionRefused::guard(static fn (): Submittal => $submittal->review((string) ($input['status'] ?? ''), (string) ($input['comment'] ?? ''), $actor)),
            'resubmit' => ConstructionRefused::guard(fn (): Submittal => $submittal->resubmit($this->contracts->date($input['due_date'] ?? null, 'Review due'))),
            default => throw ConstructionRefused::invalid('Action must be review or resubmit.'),
        };
        $this->entityManager->flush();

        return $submittal;
    }

    /** @param array<string, mixed> $fields subject_type, subject_id, caption, taken_at, latitude, longitude */
    public function addPhoto(Project $project, ?UploadedFile $upload, array $fields, User $actor): SiteFile
    {
        $type = (string) ($fields['subject_type'] ?? '');
        $subjectId = ctype_digit((string) ($fields['subject_id'] ?? '')) ? (int) $fields['subject_id'] : 0;
        $subject = match ($type) {
            'diary' => $this->diary->find($subjectId),
            'punch_item' => $this->punchItems->find($subjectId),
            'inspection' => $this->inspections->find($subjectId),
            default => throw ConstructionRefused::invalid('Attach the photo to a diary entry, a punch item or an inspection.'),
        };
        if (!($subject instanceof SiteDiaryEntry || $subject instanceof PunchItem || $subject instanceof Inspection) || $subject->getProject()->getId() !== $project->getId()) {
            throw ConstructionRefused::notFound('Diary entry, punch item or inspection not found on this project.');
        }
        $allowed = $subject instanceof SiteDiaryEntry ? $this->siteAccess->canManageSite($actor, $project) : $this->canWrite($project, $actor);
        if (!$allowed) {
            throw ConstructionRefused::forbidden('Only the site team can add photos here.');
        }
        $takenAt = null;
        if (isset($fields['taken_at']) && $fields['taken_at'] !== '') {
            $takenAt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr((string) $fields['taken_at'], 0, 16)) ?: throw ConstructionRefused::invalid('Taken at must be a date and time.');
        }
        [$latitude, $longitude] = [$this->micro($fields['latitude'] ?? null), $this->micro($fields['longitude'] ?? null)];
        $file = $this->store($project, 'photo', $upload, $actor);
        try {
            ConstructionRefused::guard(static fn (): SiteFile => $file->attachAsPhoto($type, $subjectId, (string) ($fields['caption'] ?? ''), $takenAt, $latitude, $longitude));
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            $this->entityManager->remove($file);
            $this->storage->delete($file->getStoredName());
            throw $exception;
        }

        return $file;
    }

    /** @return array{name: string, content: string, entries: list<string>} */
    public function handoverPackage(Project $project, \DateTimeImmutable $now): array
    {
        $zip = new ZipWriter();
        $manifest = [['Drawing', 'Title', 'Discipline', 'Revision', 'Status', 'Issued on', 'File', 'SHA-256']];
        foreach ($this->drawings->findBy(['project' => $project], ['number' => 'ASC']) as $drawing) {
            $revision = $drawing->getCurrentRevision();
            if ($revision === null || $revision->getStatus() !== 'as_built') {
                $manifest[] = [$drawing->getNumber(), $drawing->getTitle(), $drawing->getDiscipline(), $revision?->getRevision() ?? '', $revision?->getStatus() ?? 'no revision', $revision?->getIssuedOn()->format('Y-m-d') ?? '', 'NOT INCLUDED: no as-built revision', ''];
                continue;
            }
            $file = $revision->getFile();
            $name = 'as-built/'.$drawing->getNumber().' rev '.$revision->getRevision().' - '.$file->getOriginalName();
            $stored = $zip->add($name, $this->read($file), $revision->getIssuedOn());
            $manifest[] = [$drawing->getNumber(), $drawing->getTitle(), $drawing->getDiscipline(), $revision->getRevision(), 'as_built', $revision->getIssuedOn()->format('Y-m-d'), $stored, $file->getSha256()];
        }
        foreach ($this->submittals->findBy(['project' => $project, 'status' => ['approved', 'approved_as_noted']], ['number' => 'ASC']) as $submittal) {
            $file = $submittal->getFile();
            if ($file !== null) {
                $stored = $zip->add('approved-submittals/'.$submittal->getReference().' rev '.$submittal->getRevision().' - '.$file->getOriginalName(), $this->read($file), $now);
                $manifest[] = [$submittal->getReference(), $submittal->getTitle(), $submittal->getKind(), (string) $submittal->getRevision(), $submittal->getStatus(), '', $stored, $file->getSha256()];
            }
        }
        $warranty = [['Claim', 'Reported on', 'Location', 'Description', 'Status', 'Resolution']];
        foreach ($this->warranty->findBy(['project' => $project], ['number' => 'ASC']) as $claim) {
            $warranty[] = [$claim->getReference(), $claim->getReportedOn()->format('Y-m-d'), $claim->getLocation(), $claim->getDescription(), $claim->getStatus(), (string) $claim->getResolution()];
        }
        $zip->add('manifest.csv', $this->csv($manifest), $now);
        $zip->add('warranty-claims.csv', $this->csv($warranty), $now);

        return ['name' => sprintf('handover-project-%d-%s.zip', $project->getId(), $now->format('Ymd')), 'content' => $zip->finish(), 'entries' => $zip->names()];
    }

    public function path(SiteFile $file): string
    {
        return $this->storage->path($file->getStoredName());
    }

    /** Stores an upload as a file of the project after type detection and the virus scan. */
    public function store(Project $project, string $purpose, ?UploadedFile $upload, User $actor): SiteFile
    {
        if (!$upload instanceof UploadedFile) {
            throw ConstructionRefused::invalid('Upload a file using the file field.');
        }
        try {
            $stored = $this->storage->store($upload);
        } catch (\InvalidArgumentException $exception) {
            throw ConstructionRefused::invalid($exception->getMessage());
        } catch (ScannerUnavailable $exception) {
            throw new ConstructionRefused($exception->getMessage(), Response::HTTP_SERVICE_UNAVAILABLE);
        }
        try {
            $file = new SiteFile($project, $purpose, $stored, $actor);
        } catch (\InvalidArgumentException $exception) {
            $this->storage->delete($stored->storedName);
            throw ConstructionRefused::invalid($exception->getMessage());
        }
        $this->entityManager->persist($file);
        $this->entityManager->flush();

        return $file;
    }

    private function read(SiteFile $file): string
    {
        $content = @file_get_contents($this->path($file));
        if ($content === false) {
            throw new ConstructionRefused(sprintf('The stored file of %s is missing; restore it from the backup.', $file->getOriginalName()));
        }

        return $content;
    }

    private function micro(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !preg_match('/^(-?)(\d{1,3})(?:\.(\d{1,6}))?$/D', $value, $matches)) {
            throw ConstructionRefused::invalid('Coordinates are decimal degrees with at most six decimals.');
        }
        $micro = (int) $matches[2] * 1_000_000 + (int) str_pad($matches[3] ?? '', 6, '0');

        return $matches[1] === '-' ? -$micro : $micro;
    }

    /** @param list<list<string>> $rows */
    private function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn (string $cell): string => $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$cell : $cell, $row), escape: '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @template T of object
     * @param T $record
     * @return T
     */
    private function persistNumbered(object $record): object
    {
        $this->entityManager->persist($record);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ConstructionRefused('Another record was numbered at the same time; please try again.');
        }

        return $record;
    }

    private function requireWrite(Project $project, User $actor): void
    {
        if (!$this->canWrite($project, $actor)) {
            throw ConstructionRefused::forbidden('Only site managers, the project manager and quantity surveyors change drawings and site files.');
        }
    }
}
