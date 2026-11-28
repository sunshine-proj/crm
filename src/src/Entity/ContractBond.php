<?php

namespace App\Entity;

use App\Repository\ContractBondRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A bond or bank guarantee given to the client under the construction contract (bid, performance, advance payment,
 * retention). Tracked for its amount and expiry; reminders go out before it expires while it is still held.
 */
#[ORM\Entity(repositoryClass: ContractBondRepository::class)]
#[ORM\Table(name: 'contract_bond')]
#[ORM\Index(columns: ['status', 'expires_on'], name: 'idx_contract_bond_expiry')]
class ContractBond
{
    public const KINDS = ['bid', 'performance', 'advance_payment', 'retention'];
    public const STATUSES = ['held', 'returned', 'called'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 24)]
    private string $kind;

    #[ORM\Column(length: 180)]
    private string $issuer;

    #[ORM\Column(length: 120)]
    private string $reference;

    #[ORM\Column(type: Types::BIGINT)]
    private int $amountMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $issuedOn;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $expiresOn;

    #[ORM\Column(length: 16)]
    private string $status = 'held';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $closedOn = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Project $project, string $currency, User $recordedBy)
    {
        $this->project = $project;
        $this->currency = $currency;
        $this->recordedBy = $recordedBy;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getKind(): string { return $this->kind; }
    public function getIssuer(): string { return $this->issuer; }
    public function getReference(): string { return $this->reference; }
    public function getAmountMinor(): int { return $this->amountMinor; }
    public function getCurrency(): string { return $this->currency; }
    public function getIssuedOn(): \DateTimeImmutable { return $this->issuedOn; }
    public function getExpiresOn(): \DateTimeImmutable { return $this->expiresOn; }
    public function getStatus(): string { return $this->status; }
    public function getClosedOn(): ?\DateTimeImmutable { return $this->closedOn; }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function isHeld(): bool { return $this->status === 'held'; }

    public function describe(string $kind, string $issuer, string $reference, int $amountMinor, \DateTimeImmutable $issuedOn, \DateTimeImmutable $expiresOn): static
    {
        if (!$this->isHeld()) {
            throw new \DomainException('A returned or called bond cannot be changed.');
        }
        [$issuer, $reference] = [trim($issuer), trim($reference)];
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Bond kind must be one of '.implode(', ', self::KINDS).'.');
        }
        if ($issuer === '' || mb_strlen($issuer) > 180 || $reference === '' || mb_strlen($reference) > 120) {
            throw new \InvalidArgumentException('Give the issuing bank or insurer and the bond reference.');
        }
        if ($amountMinor < 1) {
            throw new \InvalidArgumentException('The bond amount must be positive.');
        }
        if ($expiresOn < $issuedOn) {
            throw new \InvalidArgumentException('The bond expires on or after it is issued.');
        }
        [$this->kind, $this->issuer, $this->reference, $this->amountMinor, $this->issuedOn, $this->expiresOn] = [$kind, $issuer, $reference, $amountMinor, $issuedOn, $expiresOn];

        return $this;
    }

    public function close(string $status, \DateTimeImmutable $on): static
    {
        if (!$this->isHeld()) {
            throw new \DomainException('The bond is already closed.');
        }
        if (!in_array($status, ['returned', 'called'], true)) {
            throw new \InvalidArgumentException('A bond is returned or called.');
        }
        $this->status = $status;
        $this->closedOn = $on;

        return $this;
    }
}
