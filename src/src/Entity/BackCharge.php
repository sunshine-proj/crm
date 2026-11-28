<?php

namespace App\Entity;

use App\Repository\BackChargeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A cost charged back to a subcontractor (rectifying their defects, clean-up, damage). It lowers the cost of the
 * subcontract on its cost code from when it is recorded and is deducted from the next vendor bill raised for one of
 * the subcontract's claims; cancelling is possible only before that.
 */
#[ORM\Entity(repositoryClass: BackChargeRepository::class)]
#[ORM\Table(name: 'back_charge')]
#[ORM\Index(columns: ['agreement_id', 'status'], name: 'idx_back_charge_agreement_status')]
class BackCharge
{
    public const STATUSES = ['open', 'deducted', 'cancelled'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SubcontractAgreement::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private SubcontractAgreement $agreement;

    #[ORM\Column(length: 500)]
    private string $description;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $chargedOn;

    #[ORM\Column(length: 16)]
    private string $status = 'open';

    #[ORM\ManyToOne(targetEntity: PayableBill::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?PayableBill $deductedFrom = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(SubcontractAgreement $agreement, string $description, int $amountMinor, \DateTimeImmutable $chargedOn, User $recordedBy)
    {
        $description = trim($description);
        if ($description === '' || mb_strlen($description) > 500) {
            throw new \InvalidArgumentException('Describe the back-charge in up to 500 characters.');
        }
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('A back-charge must be a positive amount.');
        }
        $this->agreement = $agreement;
        $this->description = $description;
        $this->amountMinor = $amountMinor;
        $this->chargedOn = $chargedOn;
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAgreement(): SubcontractAgreement { return $this->agreement; }
    public function getDescription(): string { return $this->description; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getChargedOn(): \DateTimeImmutable { return $this->chargedOn; }
    public function getStatus(): string { return $this->status; }
    public function getDeductedFrom(): ?PayableBill { return $this->deductedFrom; }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function countsAsRecovery(): bool { return $this->status !== 'cancelled'; }

    public function deductFrom(PayableBill $bill): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('Only an open back-charge can be deducted.');
        }
        $this->status = 'deducted';
        $this->deductedFrom = $bill;

        return $this;
    }

    public function cancel(): static
    {
        if ($this->status !== 'open') {
            throw new \DomainException('Only an open back-charge can be cancelled.');
        }
        $this->status = 'cancelled';

        return $this;
    }
}
