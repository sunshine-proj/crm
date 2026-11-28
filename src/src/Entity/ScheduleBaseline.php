<?php

namespace App\Entity;

use App\Repository\ScheduleBaselineRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A frozen copy of a project's planned task and milestone dates, compared later with the current plan and actual progress. */
#[ORM\Entity(repositoryClass: ScheduleBaselineRepository::class)]
#[ORM\Table(name: 'schedule_baseline')]
#[ORM\Index(columns: ['project_id'], name: 'idx_schedule_baseline_project')]
class ScheduleBaseline
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 120)]
    private string $name;

    /** @var list<array{type: string, id: int, title: string, start: string|null, finish: string|null}> */
    #[ORM\Column(type: Types::JSON)]
    private array $items;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $capturedBy;

    #[ORM\Column]
    private \DateTimeImmutable $capturedAt;

    /** @param list<array{type: string, id: int, title: string, start: string|null, finish: string|null}> $items */
    public function __construct(Project $project, string $name, array $items, User $capturedBy)
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120 || $items === []) {
            throw new \InvalidArgumentException('A baseline needs a name and at least one scheduled task or milestone.');
        }
        $this->project = $project;
        $this->name = $name;
        $this->items = $items;
        $this->capturedBy = $capturedBy;
        $this->capturedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getName(): string { return $this->name; }
    /** @return list<array{type: string, id: int, title: string, start: string|null, finish: string|null}> */
    public function getItems(): array { return $this->items; }
    public function getCapturedBy(): User { return $this->capturedBy; }
    public function getCapturedAt(): \DateTimeImmutable { return $this->capturedAt; }
}
