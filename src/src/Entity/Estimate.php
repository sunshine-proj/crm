<?php

namespace App\Entity;

use App\Repository\EstimateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A priced bill of quantities for a deal, in versions: version 1 is created fresh, later versions copy an earlier one.
 * Lifecycle draft → final (frozen, can be submitted with the tender) → converted (into a project contract), or
 * superseded. Markups are basis points: overhead, contingency and risk on cost, profit on cost plus those.
 */
#[ORM\Entity(repositoryClass: EstimateRepository::class)]
#[ORM\Table(name: 'estimate')]
#[ORM\UniqueConstraint(name: 'uniq_estimate_version', columns: ['deal_id', 'version'])]
class Estimate
{
    public const MARKUPS = ['overhead', 'contingency', 'risk', 'profit'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Deal::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Deal $deal;

    #[ORM\Column]
    private int $version;

    #[ORM\Column(length: 255)]
    private string $title;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 16)]
    private string $status = 'draft';

    /** @var array{overhead: int, contingency: int, risk: int, profit: int} */
    #[ORM\Column(type: Types::JSON)]
    private array $markups = ['overhead' => 0, 'contingency' => 0, 'risk' => 0, 'profit' => 0];

    #[ORM\ManyToOne(targetEntity: Estimate::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Estimate $basedOn = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Project $convertedTo = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Deal $deal, int $version, string $title, string $currency, User $createdBy, ?Estimate $basedOn = null)
    {
        if ($version < 1) {
            throw new \InvalidArgumentException('Estimate versions start at 1.');
        }
        $this->deal = $deal;
        $this->version = $version;
        $this->currency = $currency;
        $this->createdBy = $createdBy;
        $this->basedOn = $basedOn;
        $this->createdAt = new \DateTimeImmutable();
        $this->rename($title);
        if ($basedOn !== null) {
            $this->markups = $basedOn->getMarkups();
        }
    }

    public function getId(): ?int { return $this->id; }
    public function getDeal(): Deal { return $this->deal; }
    public function getVersion(): int { return $this->version; }
    public function getTitle(): string { return $this->title; }
    public function getCurrency(): string { return $this->currency; }
    public function getStatus(): string { return $this->status; }
    public function isDraft(): bool { return $this->status === 'draft'; }
    /** @return array{overhead: int, contingency: int, risk: int, profit: int} */
    public function getMarkups(): array { return $this->markups; }
    public function getBasedOn(): ?Estimate { return $this->basedOn; }
    public function getConvertedTo(): ?Project { return $this->convertedTo; }
    public function getCreatedBy(): User { return $this->createdBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    public function rename(string $title): static
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new \InvalidArgumentException('An estimate needs a title of up to 255 characters.');
        }
        $this->title = $title;
        $this->touch();

        return $this;
    }

    /** @param array<string, int> $markups basis points per markup */
    public function setMarkups(array $markups): static
    {
        $this->requireDraft();
        $clean = [];
        foreach (self::MARKUPS as $name) {
            $value = $markups[$name] ?? $this->markups[$name];
            if (!is_int($value) || $value < 0 || $value > 10_000) {
                throw new \InvalidArgumentException('Markups must be between 0% and 100%.');
            }
            $clean[$name] = $value;
        }
        $this->markups = $clean;
        $this->touch();

        return $this;
    }

    public function finalize(): static
    {
        $this->requireDraft();
        $this->status = 'final';
        $this->touch();

        return $this;
    }

    public function reopen(): static
    {
        if ($this->status !== 'final') {
            throw new \DomainException('Only a final estimate can be reopened for editing.');
        }
        $this->status = 'draft';
        $this->touch();

        return $this;
    }

    public function supersede(): static
    {
        if (in_array($this->status, ['final', 'draft'], true)) {
            $this->status = 'superseded';
            $this->touch();
        }

        return $this;
    }

    public function markConverted(Project $project): static
    {
        if ($this->status !== 'final') {
            throw new \DomainException('Only a final estimate can be converted into a contract.');
        }
        $this->status = 'converted';
        $this->convertedTo = $project;
        $this->touch();

        return $this;
    }

    public function requireDraft(): void
    {
        if ($this->status !== 'draft') {
            throw new \DomainException('Only a draft estimate can be changed; create a new version instead.');
        }
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
