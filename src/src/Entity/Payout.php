<?php

namespace App\Entity;

use App\Repository\PayoutRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Money a payment provider paid into the bank account, split into the charges, refunds, fees, chargebacks and
 * adjustments it covers (PayoutLine). Matched to the bank statement line that received it.
 */
#[ORM\Entity(repositoryClass: PayoutRepository::class)]
#[ORM\Table(name: 'payout')]
#[ORM\UniqueConstraint(name: 'uniq_payout_reference', columns: ['provider', 'provider_reference'])]
class Payout
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $provider;

    #[ORM\Column(length: 120)]
    private string $providerReference;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $arrivalDate;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $feesMinor = 0;

    #[ORM\OneToOne(targetEntity: BankStatementLine::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BankStatementLine $bankLine = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $provider, string $providerReference, int $amountMinor, string $currency, \DateTimeImmutable $arrivalDate)
    {
        [$this->provider, $this->providerReference, $this->amountMinor, $this->currency, $this->arrivalDate] = [$provider, $providerReference, $amountMinor, strtoupper($currency), $arrivalDate];
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProvider(): string { return $this->provider; }
    public function getProviderReference(): string { return $this->providerReference; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getArrivalDate(): \DateTimeImmutable { return $this->arrivalDate; }
    public function getFeesMinor(): int { return $this->feesMinor; }
    public function getBankLine(): ?BankStatementLine { return $this->bankLine; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function addFees(int $feesMinor): void
    {
        $this->feesMinor += $feesMinor;
    }

    public function matchTo(?BankStatementLine $line): void
    {
        $this->bankLine = $line;
    }
}
