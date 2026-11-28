<?php

namespace App\Entity;

use App\Repository\ChecklistTemplateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A reusable safety or quality inspection checklist for a work stage; inspections copy its questions. */
#[ORM\Entity(repositoryClass: ChecklistTemplateRepository::class)]
#[ORM\Table(name: 'checklist_template')]
class ChecklistTemplate
{
    public const DISCIPLINES = ['safety', 'quality'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $name;

    #[ORM\Column(length: 8)]
    private string $discipline;

    #[ORM\Column(length: 120)]
    private string $stage;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $questions;

    #[ORM\Column]
    private bool $active = true;

    /** @param list<string> $questions */
    public function __construct(string $name, string $discipline, string $stage, array $questions)
    {
        $this->define($name, $discipline, $stage, $questions);
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getDiscipline(): string { return $this->discipline; }
    public function getStage(): string { return $this->stage; }
    /** @return list<string> */
    public function getQuestions(): array { return $this->questions; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): static { $this->active = $active; return $this; }

    /** @param list<string> $questions */
    public function define(string $name, string $discipline, string $stage, array $questions): static
    {
        $name = trim($name);
        $stage = trim($stage);
        $questions = array_values(array_filter(array_map(static fn (string $question): string => trim($question), $questions), static fn (string $question): bool => $question !== ''));
        if ($name === '' || mb_strlen($name) > 180 || $stage === '' || mb_strlen($stage) > 120 || !in_array($discipline, self::DISCIPLINES, true)) {
            throw new \InvalidArgumentException('A checklist needs a name, a stage and the discipline (safety or quality).');
        }
        if ($questions === [] || count($questions) > 100 || max(array_map('mb_strlen', $questions)) > 255) {
            throw new \InvalidArgumentException('A checklist has 1 to 100 questions of up to 255 characters.');
        }
        $this->name = $name;
        $this->discipline = $discipline;
        $this->stage = $stage;
        $this->questions = $questions;

        return $this;
    }
}
