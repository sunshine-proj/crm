<?php

namespace App\Service\Drawings;

use App\Entity\AuthorityApproval;
use App\Entity\Drawing;
use App\Entity\DrawingRevision;
use App\Entity\SiteFile;
use App\Entity\Submittal;
use App\Entity\Transmittal;

final class DrawingPresenter
{
    public function file(SiteFile $file): array
    {
        $coordinate = static fn (?int $micro): ?string => $micro === null ? null : ($micro < 0 ? '-' : '').intdiv(abs($micro), 1_000_000).'.'.str_pad((string) (abs($micro) % 1_000_000), 6, '0', STR_PAD_LEFT);

        return [
            'id' => $file->getId(), 'purpose' => $file->getPurpose(), 'original_name' => $file->getOriginalName(), 'mime_type' => $file->getMimeType(), 'size_bytes' => $file->getSizeBytes(),
            'sha256' => $file->getSha256(), 'subject_type' => $file->getSubjectType(), 'subject_id' => $file->getSubjectId(), 'caption' => $file->getCaption(),
            'taken_at' => $file->getTakenAt()?->format('Y-m-d\TH:i'), 'latitude' => $coordinate($file->getLatitudeMicro()), 'longitude' => $coordinate($file->getLongitudeMicro()),
            'uploaded_by' => $file->getUploadedBy()->getUserIdentifier(), 'created_at' => $file->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'download_path' => '/construction/files/'.$file->getId(),
        ];
    }

    /** @param list<DrawingRevision> $revisions newest first */
    public function drawing(Drawing $drawing, array $revisions): array
    {
        return [
            'id' => $drawing->getId(), 'number' => $drawing->getNumber(), 'title' => $drawing->getTitle(), 'discipline' => $drawing->getDiscipline(),
            'current' => $drawing->getCurrentRevision() !== null ? $this->revision($drawing->getCurrentRevision()) : null,
            'revisions' => array_map($this->revision(...), $revisions),
        ];
    }

    public function revision(DrawingRevision $revision): array
    {
        return [
            'id' => $revision->getId(), 'drawing_id' => $revision->getDrawing()->getId(), 'revision' => $revision->getRevision(), 'status' => $revision->getStatus(),
            'issued_on' => $revision->getIssuedOn()->format('Y-m-d'), 'note' => $revision->getNote(), 'current' => $revision->isCurrent(),
            'file' => $this->file($revision->getFile()), 'created_by' => $revision->getCreatedBy()->getUserIdentifier(),
        ];
    }

    public function transmittal(Transmittal $transmittal): array
    {
        return [
            'id' => $transmittal->getId(), 'reference' => $transmittal->getReference(), 'recipient' => $transmittal->getRecipient(), 'purpose' => $transmittal->getPurpose(),
            'sent_on' => $transmittal->getSentOn()->format('Y-m-d'), 'revisions' => $transmittal->getRevisions(),
            'acknowledged_on' => $transmittal->getAcknowledgedOn()?->format('Y-m-d'), 'acknowledged_by' => $transmittal->getAcknowledgedBy(), 'created_by' => $transmittal->getCreatedBy()->getUserIdentifier(),
        ];
    }

    public function approval(AuthorityApproval $approval, \DateTimeImmutable $today): array
    {
        return [
            'id' => $approval->getId(), 'kind' => $approval->getKind(), 'title' => $approval->getTitle(), 'authority' => $approval->getAuthority(), 'reference' => $approval->getReference(),
            'due_date' => $approval->getDueDate()->format('Y-m-d'), 'overdue' => $approval->getStatus() === 'pending' && $approval->getDueDate() < $today,
            'status' => $approval->getStatus(), 'decided_on' => $approval->getDecidedOn()?->format('Y-m-d'), 'note' => $approval->getNote(), 'created_by' => $approval->getCreatedBy()->getUserIdentifier(),
        ];
    }

    public function submittal(Submittal $submittal, \DateTimeImmutable $today): array
    {
        return [
            'id' => $submittal->getId(), 'reference' => $submittal->getReference(), 'title' => $submittal->getTitle(), 'kind' => $submittal->getKind(),
            'supplier_name' => $submittal->getSupplier()?->getName(), 'revision' => $submittal->getRevision(), 'due_date' => $submittal->getDueDate()->format('Y-m-d'),
            'overdue' => $submittal->getStatus() === 'submitted' && $submittal->getDueDate() < $today, 'status' => $submittal->getStatus(),
            'review_comment' => $submittal->getReviewComment(), 'file' => $submittal->getFile() !== null ? $this->file($submittal->getFile()) : null, 'history' => $submittal->getHistory(),
        ];
    }
}
