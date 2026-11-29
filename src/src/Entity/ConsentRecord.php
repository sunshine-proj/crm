<?php

namespace App\Entity;

use App\Repository\ConsentRecordRepository;
use Doctrine\ORM\Mapping as ORM;

/** One decision of a customer about marketing: granted or withdrawn, when, and where (append-only). */
#[ORM\Entity(repositoryClass: ConsentRecordRepository::class)]
#[ORM\Table(name: 'consent_record')]
#[ORM\Index(columns: ['customer_id', 'id'], name: 'idx_consent_record_customer')]
class ConsentRecord
{
    public const SOURCES = ['checkout', 'account', 'customer_service', 'channel_import', 'unsubscribe', 'erasure'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Customer $customer;

    #[ORM\Column(length: 24)]
    private string $purpose = 'marketing';

    #[ORM\Column]
    private bool $granted;

    #[ORM\Column(length: 40)]
    private string $source;

    #[ORM\Column(length: 180)]
    private string $actor;

    #[ORM\Column]
    private \DateTimeImmutable $recordedAt;

    public function __construct(Customer $customer, bool $granted, string $source, string $actor, \DateTimeImmutable $recordedAt)
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException('Consent source must be one of '.implode(', ', self::SOURCES).'.');
        }
        [$this->customer, $this->granted, $this->source, $this->actor, $this->recordedAt] = [$customer, $granted, $source, mb_substr($actor, 0, 180), $recordedAt];
    }

    public function getId(): ?int { return $this->id; }
    public function getCustomer(): Customer { return $this->customer; }
    public function getPurpose(): string { return $this->purpose; }
    public function isGranted(): bool { return $this->granted; }
    public function getSource(): string { return $this->source; }
    public function getActor(): string { return $this->actor; }
    public function getRecordedAt(): \DateTimeImmutable { return $this->recordedAt; }
}
