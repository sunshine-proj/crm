<?php

namespace App\Entity;

use App\Repository\SiteFileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A file of a construction project kept in document storage (content-detected type, SHA-256, virus scan): a drawing
 * revision, a submittal document, or a site photo attached to a diary entry or punch item with the time and, when
 * the phone provides it, the place it was taken (micro-degrees).
 */
#[ORM\Entity(repositoryClass: SiteFileRepository::class)]
#[ORM\Table(name: 'site_file')]
#[ORM\Index(columns: ['project_id', 'purpose'], name: 'idx_site_file_project')]
#[ORM\Index(columns: ['subject_type', 'subject_id'], name: 'idx_site_file_subject')]
class SiteFile
{
    public const PURPOSES = ['drawing', 'submittal', 'photo', 'signoff'];
    public const PHOTO_SUBJECTS = ['diary', 'punch_item', 'inspection'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 12)]
    private string $purpose;

    #[ORM\Column(length: 48)]
    private string $storedName;

    #[ORM\Column(length: 255)]
    private string $originalName;

    #[ORM\Column(length: 120)]
    private string $mimeType;

    #[ORM\Column]
    private int $sizeBytes;

    #[ORM\Column(length: 64)]
    private string $sha256;

    #[ORM\Column(length: 12, nullable: true)]
    private ?string $subjectType = null;

    #[ORM\Column(nullable: true)]
    private ?int $subjectId = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $caption = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $takenAt = null;

    #[ORM\Column(nullable: true)]
    private ?int $latitudeMicro = null;

    #[ORM\Column(nullable: true)]
    private ?int $longitudeMicro = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $uploadedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, string $purpose, StoredFile $file, User $uploadedBy)
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new \InvalidArgumentException('Unknown file purpose.');
        }
        if ($purpose === 'photo' && !in_array($file->mimeType, ['image/jpeg', 'image/png'], true)) {
            throw new \InvalidArgumentException('Photos must be JPEG or PNG images.');
        }
        if ($purpose === 'drawing' && !in_array($file->mimeType, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw new \InvalidArgumentException('Drawings must be PDF, JPEG or PNG files.');
        }
        $this->project = $project;
        $this->purpose = $purpose;
        $this->storedName = $file->storedName;
        $this->originalName = $file->originalName;
        $this->mimeType = $file->mimeType;
        $this->sizeBytes = $file->sizeBytes;
        $this->sha256 = $file->sha256;
        $this->uploadedBy = $uploadedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getPurpose(): string { return $this->purpose; }
    public function getStoredName(): string { return $this->storedName; }
    public function getOriginalName(): string { return $this->originalName; }
    public function getMimeType(): string { return $this->mimeType; }
    public function getSizeBytes(): int { return $this->sizeBytes; }
    public function getSha256(): string { return $this->sha256; }
    public function getSubjectType(): ?string { return $this->subjectType; }
    public function getSubjectId(): ?int { return $this->subjectId; }
    public function getCaption(): ?string { return $this->caption; }
    public function getTakenAt(): ?\DateTimeImmutable { return $this->takenAt; }
    public function getLatitudeMicro(): ?int { return $this->latitudeMicro; }
    public function getLongitudeMicro(): ?int { return $this->longitudeMicro; }
    public function getUploadedBy(): User { return $this->uploadedBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function attachAsPhoto(string $subjectType, int $subjectId, string $caption, ?\DateTimeImmutable $takenAt, ?int $latitudeMicro, ?int $longitudeMicro): static
    {
        if ($this->purpose !== 'photo' || !in_array($subjectType, self::PHOTO_SUBJECTS, true)) {
            throw new \InvalidArgumentException('Photos are attached to a diary entry or a punch item.');
        }
        if (($latitudeMicro === null) !== ($longitudeMicro === null) || ($latitudeMicro !== null && (abs($latitudeMicro) > 90_000_000 || abs($longitudeMicro) > 180_000_000))) {
            throw new \InvalidArgumentException('Give both coordinates within range, or neither.');
        }
        $caption = trim($caption);
        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId;
        $this->caption = $caption === '' ? null : mb_substr($caption, 0, 255);
        $this->takenAt = $takenAt;
        $this->latitudeMicro = $latitudeMicro;
        $this->longitudeMicro = $longitudeMicro;

        return $this;
    }
}
