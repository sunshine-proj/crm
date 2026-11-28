<?php

namespace App\Entity;

use App\Repository\DrawingRepository;
use Doctrine\ORM\Mapping as ORM;

/** A drawing of a project's register; its revisions (DrawingRevision) carry the files, the latest one is current. */
#[ORM\Entity(repositoryClass: DrawingRepository::class)]
#[ORM\Table(name: 'drawing')]
#[ORM\UniqueConstraint(name: 'uniq_drawing_number', columns: ['project_id', 'number'])]
class Drawing
{
    public const DISCIPLINES = ['architectural', 'structural', 'mechanical', 'electrical', 'civil', 'other'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 40)]
    private string $number;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 16)]
    private string $discipline;

    #[ORM\OneToOne(targetEntity: DrawingRevision::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DrawingRevision $currentRevision = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, string $number, string $title, string $discipline)
    {
        $this->project = $project;
        $this->createdAt = new \DateTimeImmutable();
        $this->describe($number, $title, $discipline);
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getNumber(): string { return $this->number; }
    public function getTitle(): string { return $this->title; }
    public function getDiscipline(): string { return $this->discipline; }
    public function getCurrentRevision(): ?DrawingRevision { return $this->currentRevision; }

    public function describe(string $number, string $title, string $discipline): static
    {
        $number = trim($number);
        $title = trim($title);
        if ($number === '' || mb_strlen($number) > 40 || $title === '' || mb_strlen($title) > 255 || !in_array($discipline, self::DISCIPLINES, true)) {
            throw new \InvalidArgumentException('A drawing needs a number (up to 40 characters), a title and a discipline.');
        }
        $this->number = $number;
        $this->title = $title;
        $this->discipline = $discipline;

        return $this;
    }

    public function makeCurrent(DrawingRevision $revision): static
    {
        if ($revision->getDrawing() !== $this) {
            throw new \InvalidArgumentException('The revision belongs to another drawing.');
        }
        $this->currentRevision = $revision;

        return $this;
    }
}
