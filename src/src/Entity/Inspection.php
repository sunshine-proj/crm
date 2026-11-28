<?php

namespace App\Entity;

use App\Repository\InspectionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A safety or quality inspection on a project from a checklist template: the questions are copied at the start and
 * answered pass, fail or not applicable. Completing it records who signed it; failed quality checks can raise
 * punch items.
 */
#[ORM\Entity(repositoryClass: InspectionRepository::class)]
#[ORM\Table(name: 'inspection')]
#[ORM\Index(columns: ['project_id', 'inspection_date'], name: 'idx_inspection_project_date')]
class Inspection
{
    public const RESULTS = ['pass', 'fail', 'na'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\ManyToOne(targetEntity: ChecklistTemplate::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ChecklistTemplate $template;

    #[ORM\Column(length: 180)]
    private string $title;

    #[ORM\Column(length: 8)]
    private string $discipline;

    #[ORM\Column(length: 180)]
    private string $location;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $inspectionDate;

    /** @var list<array{question: string, result: string|null, note: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $answers;

    #[ORM\Column(length: 12)]
    private string $status = 'draft';

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $signedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $inspector;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, ChecklistTemplate $template, string $location, \DateTimeImmutable $date, User $inspector)
    {
        $location = trim($location);
        if ($location === '' || mb_strlen($location) > 180) {
            throw new \InvalidArgumentException('Give the location or work stage inspected.');
        }
        $this->project = $project;
        $this->template = $template;
        $this->title = $template->getName();
        $this->discipline = $template->getDiscipline();
        $this->location = $location;
        $this->inspectionDate = $date;
        $this->inspector = $inspector;
        $this->answers = array_map(static fn (string $question): array => ['question' => $question, 'result' => null, 'note' => ''], $template->getQuestions());
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getTitle(): string { return $this->title; }
    public function getDiscipline(): string { return $this->discipline; }
    public function getLocation(): string { return $this->location; }
    public function getInspectionDate(): \DateTimeImmutable { return $this->inspectionDate; }
    /** @return list<array{question: string, result: string|null, note: string}> */
    public function getAnswers(): array { return $this->answers; }
    public function getStatus(): string { return $this->status; }
    public function getSignedBy(): ?string { return $this->signedBy; }
    public function getCompletedAt(): ?\DateTimeImmutable { return $this->completedAt; }
    public function getInspector(): User { return $this->inspector; }
    public function failedCount(): int { return count(array_filter($this->answers, static fn (array $answer): bool => $answer['result'] === 'fail')); }

    /** @param array<int, array{result: string, note?: string}> $answers by question index */
    public function answer(array $answers): static
    {
        if ($this->status !== 'draft') {
            throw new \DomainException('A completed inspection cannot be changed.');
        }
        foreach ($answers as $index => $answer) {
            if (!isset($this->answers[$index]) || !in_array($answer['result'] ?? null, self::RESULTS, true) || mb_strlen($answer['note'] ?? '') > 500) {
                throw new \InvalidArgumentException('Answer each listed question with pass, fail or na (and an optional note).');
            }
            $this->answers[$index]['result'] = $answer['result'];
            $this->answers[$index]['note'] = trim($answer['note'] ?? '');
        }

        return $this;
    }

    public function complete(string $signedBy): static
    {
        if ($this->status !== 'draft') {
            throw new \DomainException('The inspection is already completed.');
        }
        $signedBy = trim($signedBy);
        if ($signedBy === '' || mb_strlen($signedBy) > 180) {
            throw new \InvalidArgumentException('Sign the inspection with your name.');
        }
        foreach ($this->answers as $answer) {
            if ($answer['result'] === null) {
                throw new \DomainException('Answer every question before completing the inspection.');
            }
            if ($answer['result'] === 'fail' && $answer['note'] === '') {
                throw new \DomainException('Note what failed for every failed question.');
            }
        }
        $this->status = 'completed';
        $this->signedBy = $signedBy;
        $this->completedAt = new \DateTimeImmutable();

        return $this;
    }
}
