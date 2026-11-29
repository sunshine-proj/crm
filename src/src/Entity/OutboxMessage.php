<?php

namespace App\Entity;

use App\Repository\OutboxMessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One event for one webhook endpoint, written in the same transaction as the change it reports (transactional
 * outbox) and delivered later by `app:outbox:dispatch` with retries and backoff. After the last attempt it is dead
 * and can be retried by hand; the delivery id lets receivers ignore duplicates.
 */
#[ORM\Entity(repositoryClass: OutboxMessageRepository::class)]
#[ORM\Table(name: 'outbox_message')]
#[ORM\Index(columns: ['status', 'next_attempt_at'], name: 'idx_outbox_due')]
#[ORM\UniqueConstraint(name: 'uniq_outbox_dedupe', columns: ['dedupe_key'])]
class OutboxMessage
{
    public const MAX_ATTEMPTS = 8;
    /** Seconds to wait after each failed attempt. */
    private const BACKOFF = [60, 300, 900, 3600, 10800, 21600, 43200];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 36)]
    private string $deliveryId;

    /** A channel webhook endpoint, or null for a message to a fulfilment partner. */
    #[ORM\ManyToOne(targetEntity: WebhookEndpoint::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?WebhookEndpoint $endpoint = null;

    #[ORM\ManyToOne(targetEntity: FulfilmentPartner::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?FulfilmentPartner $partner = null;

    #[ORM\Column(length: 32)]
    private string $event;

    #[ORM\Column(type: Types::JSON)]
    private array $payload;

    #[ORM\Column(length: 16)]
    private string $status = 'pending';

    #[ORM\Column(options: ['default' => 0])]
    private int $attempts = 0;

    #[ORM\Column]
    private \DateTimeImmutable $nextAttemptAt;

    #[ORM\Column(nullable: true)]
    private ?int $lastStatusCode = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $lastError = null;

    /** Set for messages that may exist only once (for example one fulfilment request per partner and order). */
    #[ORM\Column(length: 80, nullable: true)]
    private ?string $dedupeKey = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deliveredAt = null;

    /** @param array<string, mixed> $payload */
    public function __construct(WebhookEndpoint|FulfilmentPartner $target, string $event, array $payload)
    {
        if ($target instanceof WebhookEndpoint) {
            $this->endpoint = $target;
        } else {
            $this->partner = $target;
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $this->deliveryId = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        [$this->event, $this->payload] = [$event, $payload];
        $this->createdAt = new \DateTimeImmutable();
        $this->nextAttemptAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getDeliveryId(): string { return $this->deliveryId; }
    public function getEndpoint(): ?WebhookEndpoint { return $this->endpoint; }
    public function getPartner(): ?FulfilmentPartner { return $this->partner; }
    public function getUrl(): string { return $this->endpoint?->getUrl() ?? (string) $this->partner?->getUrl(); }
    public function getSealedSecret(): string { return $this->endpoint?->getSealedSecret() ?? (string) $this->partner?->getSealedSecret(); }
    public function getEvent(): string { return $this->event; }
    /** @return array<string, mixed> */
    public function getPayload(): array { return $this->payload; }
    public function getStatus(): string { return $this->status; }
    public function getAttempts(): int { return $this->attempts; }
    public function getNextAttemptAt(): \DateTimeImmutable { return $this->nextAttemptAt; }
    public function getLastStatusCode(): ?int { return $this->lastStatusCode; }
    public function getLastError(): ?string { return $this->lastError; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getDeliveredAt(): ?\DateTimeImmutable { return $this->deliveredAt; }

    public function dedupe(string $key): void
    {
        $this->dedupeKey = mb_substr($key, 0, 80);
    }

    public function delivered(int $statusCode, \DateTimeImmutable $at): void
    {
        ++$this->attempts;
        [$this->status, $this->lastStatusCode, $this->lastError, $this->deliveredAt] = ['delivered', $statusCode, null, $at];
    }

    public function failed(?int $statusCode, string $error, \DateTimeImmutable $at): void
    {
        ++$this->attempts;
        $this->lastStatusCode = $statusCode;
        $this->lastError = mb_substr($error, 0, 500);
        if ($this->attempts >= self::MAX_ATTEMPTS) {
            $this->status = 'dead';

            return;
        }
        $this->status = 'failed';
        $this->nextAttemptAt = $at->modify(sprintf('+%d seconds', self::BACKOFF[$this->attempts - 1] ?? 43200));
    }

    /** A dead message is sent again on the next run, with a fresh round of attempts. */
    public function retry(\DateTimeImmutable $at): void
    {
        if ($this->status === 'delivered') {
            throw new \DomainException('This message was delivered.');
        }
        [$this->status, $this->attempts, $this->nextAttemptAt] = ['pending', 0, $at];
    }
}
