<?php

namespace App\Entity;

use App\Repository\DrawingRevisionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One issued revision of a drawing with its file and status: preliminary, for construction or as built. */
#[ORM\Entity(repositoryClass: DrawingRevisionRepository::class)]
#[ORM\Table(name: 'drawing_revision')]
#[ORM\UniqueConstraint(name: 'uniq_drawing_revision', columns: ['drawing_id', 'revision'])]
class DrawingRevision
{
    public const STATUSES = ['preliminary', 'for_construction', 'as_built'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Drawing::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Drawing $drawing;

    #[ORM\Column(length: 8)]
    private string $revision;

    #[ORM\Column(length: 16)]
    private string $status;

    #[ORM\ManyToOne(targetEntity: SiteFile::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private SiteFile $file;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $issuedOn;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $note;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Drawing $drawing, string $revision, string $status, SiteFile $file, \DateTimeImmutable $issuedOn, string $note, User $createdBy)
    {
        $revision = trim($revision);
        if ($revision === '' || mb_strlen($revision) > 8 || !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('A revision needs a short code (up to 8 characters) and a status: preliminary, for_construction or as_built.');
        }
        if ($file->getPurpose() !== 'drawing' || $file->getProject()->getId() !== $drawing->getProject()->getId()) {
            throw new \InvalidArgumentException('The file is not a drawing file of this project.');
        }
        $this->drawing = $drawing;
        $this->revision = $revision;
        $this->status = $status;
        $this->file = $file;
        $this->issuedOn = $issuedOn;
        $this->note = trim($note) === '' ? null : mb_substr(trim($note), 0, 500);
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getDrawing(): Drawing { return $this->drawing; }
    public function getRevision(): string { return $this->revision; }
    public function getStatus(): string { return $this->status; }
    public function getFile(): SiteFile { return $this->file; }
    public function getIssuedOn(): \DateTimeImmutable { return $this->issuedOn; }
    public function getNote(): ?string { return $this->note; }
    public function getCreatedBy(): User { return $this->createdBy; }
    public function isCurrent(): bool { return $this->drawing->getCurrentRevision() === $this; }
}
