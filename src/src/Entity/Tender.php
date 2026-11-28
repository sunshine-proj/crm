<?php

namespace App\Entity;

use App\Repository\TenderRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Tender for a deal: submission deadline, bid bond, the estimate and price submitted, and the result. Winning a
 * tender lets its submitted estimate be converted into a project's contract items and cost-code budgets.
 */
#[ORM\Entity(repositoryClass: TenderRepository::class)]
#[ORM\Table(name: 'tender')]
#[ORM\UniqueConstraint(name: 'uniq_tender_deal', columns: ['deal_id'])]
class Tender
{
    public const RESULTS = ['pending', 'won', 'lost', 'withdrawn'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: Deal::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Deal $deal;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $submissionDeadline;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $bidBondMinor = 0;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $bidBondExpiry = null;

    #[ORM\Column(length: 16)]
    private string $result = 'pending';

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $submittedPriceMinor = null;

    #[ORM\ManyToOne(targetEntity: Estimate::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Estimate $submittedEstimate = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $resultReason = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $winningPriceMinor = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Deal $deal, string $currency, \DateTimeImmutable $deadline)
    {
        $this->deal = $deal;
        $this->currency = $currency;
        $this->submissionDeadline = $deadline;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getDeal(): Deal { return $this->deal; }
    public function getCurrency(): string { return $this->currency; }
    public function getSubmissionDeadline(): \DateTimeImmutable { return $this->submissionDeadline; }
    public function getBidBondMinor(): int { return $this->bidBondMinor; }
    public function getBidBondExpiry(): ?\DateTimeImmutable { return $this->bidBondExpiry; }
    public function getResult(): string { return $this->result; }
    public function getSubmittedPriceMinor(): ?int { return $this->submittedPriceMinor; }
    public function getSubmittedEstimate(): ?Estimate { return $this->submittedEstimate; }
    public function getSubmittedAt(): ?\DateTimeImmutable { return $this->submittedAt; }
    public function getResultReason(): ?string { return $this->resultReason; }
    public function getWinningPriceMinor(): ?int { return $this->winningPriceMinor; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
    public function isSubmitted(): bool { return $this->submittedAt !== null; }

    public function plan(\DateTimeImmutable $deadline, int $bidBondMinor, ?\DateTimeImmutable $bidBondExpiry): static
    {
        if ($this->result !== 'pending') {
            throw new \DomainException('A decided tender cannot be changed.');
        }
        if ($bidBondMinor < 0 || ($bidBondMinor > 0 && $bidBondExpiry === null)) {
            throw new \InvalidArgumentException('A bid bond needs an amount and an expiry date.');
        }
        $this->submissionDeadline = $deadline;
        $this->bidBondMinor = $bidBondMinor;
        $this->bidBondExpiry = $bidBondMinor > 0 ? $bidBondExpiry : null;

        return $this;
    }

    public function submit(Estimate $estimate, int $priceMinor): static
    {
        if ($this->result !== 'pending' || $this->submittedAt !== null) {
            throw new \DomainException('The tender has already been submitted.');
        }
        if ($estimate->getDeal()->getId() !== $this->deal->getId() || $estimate->getCurrency() !== $this->currency) {
            throw new \InvalidArgumentException('Submit an estimate of this deal in the tender currency.');
        }
        $this->submittedEstimate = $estimate;
        $this->submittedPriceMinor = $priceMinor;
        $this->submittedAt = new \DateTimeImmutable();

        return $this;
    }

    public function decide(string $result, ?string $reason, ?int $winningPriceMinor): static
    {
        if ($this->result !== 'pending') {
            throw new \DomainException('The tender result has already been recorded.');
        }
        if (!in_array($result, ['won', 'lost', 'withdrawn'], true)) {
            throw new \InvalidArgumentException('Result must be won, lost or withdrawn.');
        }
        if ($result === 'won' && $this->submittedAt === null) {
            throw new \DomainException('Only a submitted tender can be won.');
        }
        $reason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null;
        if ($result === 'lost' && $reason === null) {
            throw new \InvalidArgumentException('Record why the tender was lost.');
        }
        $this->result = $result;
        $this->resultReason = $reason;
        $this->winningPriceMinor = $result === 'lost' ? $winningPriceMinor : null;
        $this->decidedAt = new \DateTimeImmutable();

        return $this;
    }
}
