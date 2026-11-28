<?php

namespace App\Entity;

use App\Repository\ContractItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A billable line of the client contract (schedule of values): an original bill item, or the item an approved change
 * order adds. Variation items may be negative (omissions). Payment applications claim cumulative progress per item.
 */
#[ORM\Entity(repositoryClass: ContractItemRepository::class)]
#[ORM\Table(name: 'contract_item')]
#[ORM\UniqueConstraint(name: 'uniq_contract_item_code', columns: ['contract_id', 'code'])]
#[ORM\UniqueConstraint(name: 'uniq_contract_item_change_order', columns: ['change_order_id'])]
class ContractItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ConstructionContract::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private ConstructionContract $contract;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $description;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\ManyToOne(targetEntity: CostCode::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CostCode $costCode;

    #[ORM\OneToOne(targetEntity: ChangeOrder::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?ChangeOrder $changeOrder = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(ConstructionContract $contract, string $code, string $description, int $amountMinor, ?CostCode $costCode)
    {
        $this->contract = $contract;
        $this->update($code, $description, $amountMinor, $costCode);
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function forChangeOrder(ConstructionContract $contract, ChangeOrder $changeOrder): self
    {
        $item = new self($contract, $changeOrder->getReference(), 'Variation: '.$changeOrder->getTitle(), 0, null);
        $item->changeOrder = $changeOrder;

        // Set the amount once the item is known to be a variation, which may be negative (an omission).
        return $item->update($item->code, $item->description, $changeOrder->getRevenueMinor(), null);
    }

    public function getId(): ?int { return $this->id; }
    public function getContract(): ConstructionContract { return $this->contract; }
    public function getCode(): string { return $this->code; }
    public function getDescription(): string { return $this->description; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getCostCode(): ?CostCode { return $this->costCode; }
    public function getChangeOrder(): ?ChangeOrder { return $this->changeOrder; }
    public function isVariation(): bool { return $this->changeOrder !== null; }

    public function update(string $code, string $description, int $amountMinor, ?CostCode $costCode): static
    {
        $code = trim($code);
        $description = mb_substr(trim($description), 0, 255);
        if ($code === '' || mb_strlen($code) > 32 || $description === '') {
            throw new \InvalidArgumentException('A contract item needs a code of up to 32 characters and a description.');
        }
        if ($this->changeOrder === null && $amountMinor < 0) {
            throw new \InvalidArgumentException('Original contract items cannot be negative; record omissions as change orders.');
        }
        if ($costCode !== null && $costCode->getProject()->getId() !== $this->contract->getProject()->getId()) {
            throw new \InvalidArgumentException('The cost code belongs to another project.');
        }
        $this->code = $code;
        $this->description = $description;
        $this->amountMinor = $amountMinor;
        $this->costCode = $costCode;

        return $this;
    }

    /** Whether a cumulative progress amount lies between zero and the item amount (either sign). */
    public function accepts(int $cumulativeMinor): bool
    {
        return $cumulativeMinor >= min(0, $this->amountMinor) && $cumulativeMinor <= max(0, $this->amountMinor);
    }
}
