<?php

namespace App\Entity;

use App\Repository\EstimateSectionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** A section of a bill of quantities, optionally with its own markups instead of the estimate's. */
#[ORM\Entity(repositoryClass: EstimateSectionRepository::class)]
#[ORM\Table(name: 'estimate_section')]
#[ORM\UniqueConstraint(name: 'uniq_estimate_section_code', columns: ['estimate_id', 'code'])]
class EstimateSection
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Estimate::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Estimate $estimate;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column]
    private int $position;

    /** @var array{overhead: int, contingency: int, risk: int, profit: int}|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $markups = null;

    public function __construct(Estimate $estimate, string $code, string $title, int $position)
    {
        $this->estimate = $estimate;
        $this->position = $position;
        $this->describe($code, $title);
    }

    public function getId(): ?int { return $this->id; }
    public function getEstimate(): Estimate { return $this->estimate; }
    public function getCode(): string { return $this->code; }
    public function getTitle(): string { return $this->title; }
    public function getPosition(): int { return $this->position; }
    /** @return array{overhead: int, contingency: int, risk: int, profit: int}|null */
    public function getMarkups(): ?array { return $this->markups; }
    /** @return array{overhead: int, contingency: int, risk: int, profit: int} */
    public function effectiveMarkups(): array { return $this->markups ?? $this->estimate->getMarkups(); }

    public function describe(string $code, string $title): static
    {
        $code = trim($code);
        $title = trim($title);
        if ($code === '' || mb_strlen($code) > 32 || $title === '' || mb_strlen($title) > 255) {
            throw new \InvalidArgumentException('A section needs a code (up to 32 characters) and a title.');
        }
        $this->code = $code;
        $this->title = $title;

        return $this;
    }

    /** @param array{overhead: int, contingency: int, risk: int, profit: int}|null $markups */
    public function overrideMarkups(?array $markups): static
    {
        if ($markups !== null) {
            foreach (Estimate::MARKUPS as $name) {
                if (!is_int($markups[$name] ?? null) || $markups[$name] < 0 || $markups[$name] > 10_000) {
                    throw new \InvalidArgumentException('Section markups must all be between 0% and 100%.');
                }
            }
            $markups = array_intersect_key($markups, array_flip(Estimate::MARKUPS));
        }
        $this->markups = $markups;

        return $this;
    }

    public function copyFor(Estimate $estimate): self
    {
        $copy = new self($estimate, $this->code, $this->title, $this->position);
        $copy->markups = $this->markups;

        return $copy;
    }
}
