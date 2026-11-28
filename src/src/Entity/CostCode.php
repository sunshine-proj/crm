<?php

namespace App\Entity;

use App\Repository\CostCodeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A cost code (work breakdown item) of a construction project, in the contract currency. The original budget is
 * locked with the contract once billing starts; approved change orders adjust it on top. The forecast to complete
 * is the quantity surveyor's estimate of cost still to come that is not yet committed to a subcontract.
 */
#[ORM\Entity(repositoryClass: CostCodeRepository::class)]
#[ORM\Table(name: 'cost_code')]
#[ORM\UniqueConstraint(name: 'uniq_cost_code_project_code', columns: ['project_id', 'code'])]
class CostCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(type: Types::BIGINT)]
    private int $budgetMinor;

    /** Uncommitted cost still expected; null means "the rest of the budget". */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $forecastToCompleteMinor = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $forecastUpdatedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $forecastUpdatedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, string $code, string $name, int $budgetMinor)
    {
        $this->project = $project;
        $this->rename($code, $name);
        $this->setBudgetMinor($budgetMinor);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getBudgetMinor(): int { return $this->budgetMinor; }
    public function getForecastToCompleteMinor(): ?int { return $this->forecastToCompleteMinor; }
    public function getForecastUpdatedBy(): ?User { return $this->forecastUpdatedBy; }
    public function getForecastUpdatedAt(): ?\DateTimeImmutable { return $this->forecastUpdatedAt; }

    public function rename(string $code, string $name): static
    {
        $code = trim($code);
        $name = trim($name);
        if ($code === '' || mb_strlen($code) > 32 || $name === '' || mb_strlen($name) > 255) {
            throw new \InvalidArgumentException('A cost code needs a code of up to 32 characters and a name of up to 255.');
        }
        $this->code = $code;
        $this->name = $name;

        return $this;
    }

    public function setBudgetMinor(int $budgetMinor): static
    {
        if ($budgetMinor < 0) {
            throw new \InvalidArgumentException('A cost code budget cannot be negative.');
        }
        $this->budgetMinor = $budgetMinor;

        return $this;
    }

    public function forecast(?int $toCompleteMinor, User $by): static
    {
        if ($toCompleteMinor !== null && $toCompleteMinor < 0) {
            throw new \InvalidArgumentException('The forecast to complete cannot be negative.');
        }
        $this->forecastToCompleteMinor = $toCompleteMinor;
        $this->forecastUpdatedBy = $by;
        $this->forecastUpdatedAt = new \DateTimeImmutable();

        return $this;
    }
}
