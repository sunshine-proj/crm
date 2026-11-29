<?php

namespace App\Entity;

use App\Repository\PayoutLineRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** One balance transaction of a payout: a charge, refund, chargeback, fee or adjustment, gross, fee and net. */
#[ORM\Entity(repositoryClass: PayoutLineRepository::class)]
#[ORM\Table(name: 'payout_line')]
#[ORM\Index(columns: ['payout_id'], name: 'idx_payout_line_payout')]
class PayoutLine
{
    public const KINDS = ['charge', 'refund', 'chargeback', 'fee', 'adjustment'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Payout::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Payout $payout;

    #[ORM\Column(length: 12)]
    private string $kind;

    #[ORM\ManyToOne(targetEntity: OrderPayment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OrderPayment $payment;

    #[ORM\Column(length: 120)]
    private string $providerReference;

    #[ORM\Column(type: Types::BIGINT)]
    private int $grossMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $feeMinor;

    #[ORM\Column(type: Types::BIGINT)]
    private int $netMinor;

    public function __construct(Payout $payout, string $kind, ?OrderPayment $payment, string $providerReference, int $grossMinor, int $feeMinor, int $netMinor)
    {
        if (!in_array($kind, self::KINDS, true)) {
            $kind = 'adjustment';
        }
        [$this->payout, $this->kind, $this->payment, $this->providerReference, $this->grossMinor, $this->feeMinor, $this->netMinor] = [$payout, $kind, $payment, mb_substr($providerReference, 0, 120), $grossMinor, $feeMinor, $netMinor];
    }

    public function getId(): ?int { return $this->id; }
    public function getKind(): string { return $this->kind; }
    public function getPayment(): ?OrderPayment { return $this->payment; }
    public function getProviderReference(): string { return $this->providerReference; }
    public function getGrossMinor(): int { return $this->grossMinor; }
    public function getFeeMinor(): int { return $this->feeMinor; }
    public function getNetMinor(): int { return $this->netMinor; }
}
