<?php

namespace App\Entity;

use App\Repository\RetentionReleaseRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Part of the client retention released and invoiced, for example half at practical completion and the rest after
 * the defects liability period. Deleting the draft invoice removes the release, so the amount is held again.
 */
#[ORM\Entity(repositoryClass: RetentionReleaseRepository::class)]
#[ORM\Table(name: 'retention_release')]
#[ORM\Index(columns: ['project_id'], name: 'idx_retention_release_project')]
#[ORM\UniqueConstraint(name: 'uniq_retention_release_invoice', columns: ['invoice_id'])]
class RetentionRelease
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(length: 255)]
    private string $reason;

    #[ORM\ManyToOne(targetEntity: Invoice::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Invoice $invoice;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, int $amountMinor, string $currency, string $reason, Invoice $invoice, User $createdBy)
    {
        $reason = trim($reason);
        if ($amountMinor < 1 || $reason === '' || mb_strlen($reason) > 255) {
            throw new \InvalidArgumentException('A retention release needs a positive amount and a reason of up to 255 characters.');
        }
        $this->project = $project;
        $this->amountMinor = $amountMinor;
        $this->currency = $currency;
        $this->reason = $reason;
        $this->invoice = $invoice;
        $this->createdBy = $createdBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getReason(): string { return $this->reason; }
    public function getInvoice(): Invoice { return $this->invoice; }
    public function getCreatedBy(): User { return $this->createdBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
