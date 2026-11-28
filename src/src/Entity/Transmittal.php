<?php

namespace App\Entity;

use App\Repository\TransmittalRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Which drawing revisions went to whom, when and why (TR-001…), and when the recipient acknowledged them. */
#[ORM\Entity(repositoryClass: TransmittalRepository::class)]
#[ORM\Table(name: 'transmittal')]
#[ORM\UniqueConstraint(name: 'uniq_transmittal_number', columns: ['project_id', 'number'])]
class Transmittal
{
    public const PURPOSES = ['for_information', 'for_approval', 'for_construction', 'as_built'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column]
    private int $number;

    #[ORM\Column(length: 180)]
    private string $recipient;

    #[ORM\Column(length: 16)]
    private string $purpose;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $sentOn;

    /** @var list<array{revision_id: int, drawing_number: string, title: string, revision: string, status: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $revisions;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $acknowledgedOn = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $acknowledgedBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    /** @param list<DrawingRevision> $revisions */
    public function __construct(Project $project, int $number, string $recipient, string $purpose, \DateTimeImmutable $sentOn, array $revisions, User $createdBy)
    {
        $recipient = trim($recipient);
        if ($recipient === '' || mb_strlen($recipient) > 180 || !in_array($purpose, self::PURPOSES, true) || $revisions === [] || count($revisions) > 200) {
            throw new \InvalidArgumentException('A transmittal needs a recipient, a purpose and 1 to 200 drawing revisions.');
        }
        foreach ($revisions as $revision) {
            if ($revision->getDrawing()->getProject()->getId() !== $project->getId()) {
                throw new \InvalidArgumentException('Every revision must belong to this project.');
            }
        }
        $this->project = $project;
        $this->number = $number;
        $this->recipient = $recipient;
        $this->purpose = $purpose;
        $this->sentOn = $sentOn;
        $this->createdBy = $createdBy;
        $this->revisions = array_map(static fn (DrawingRevision $revision): array => ['revision_id' => (int) $revision->getId(), 'drawing_number' => $revision->getDrawing()->getNumber(), 'title' => $revision->getDrawing()->getTitle(), 'revision' => $revision->getRevision(), 'status' => $revision->getStatus()], array_values($revisions));
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getReference(): string { return sprintf('TR-%03d', $this->number); }
    public function getRecipient(): string { return $this->recipient; }
    public function getPurpose(): string { return $this->purpose; }
    public function getSentOn(): \DateTimeImmutable { return $this->sentOn; }
    /** @return list<array{revision_id: int, drawing_number: string, title: string, revision: string, status: string}> */
    public function getRevisions(): array { return $this->revisions; }
    public function getAcknowledgedOn(): ?\DateTimeImmutable { return $this->acknowledgedOn; }
    public function getAcknowledgedBy(): ?string { return $this->acknowledgedBy; }
    public function getCreatedBy(): User { return $this->createdBy; }

    public function acknowledge(\DateTimeImmutable $on, string $by): static
    {
        if ($this->acknowledgedOn !== null) {
            throw new \DomainException('The transmittal is already acknowledged.');
        }
        $by = trim($by);
        if ($by === '' || mb_strlen($by) > 180 || $on < $this->sentOn) {
            throw new \InvalidArgumentException('Record who acknowledged it, on or after the day it was sent.');
        }
        $this->acknowledgedOn = $on;
        $this->acknowledgedBy = $by;

        return $this;
    }
}
