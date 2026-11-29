<?php

namespace App\Entity;

use App\Repository\ChannelSyncLogRepository;
use Doctrine\ORM\Mapping as ORM;

/** What went in and out of a channel: connector calls received and webhook deliveries (append-only). */
#[ORM\Entity(repositoryClass: ChannelSyncLogRepository::class)]
#[ORM\Table(name: 'channel_sync_log')]
#[ORM\Index(columns: ['channel_id', 'id'], name: 'idx_channel_sync_log_channel')]
class ChannelSyncLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SalesChannel $channel;

    /** in (received from the channel) or out (sent to it). */
    #[ORM\Column(length: 3)]
    private string $direction;

    #[ORM\Column(length: 32)]
    private string $kind;

    /** ok, failed or refused */
    #[ORM\Column(length: 8)]
    private string $status;

    #[ORM\Column(length: 500)]
    private string $message;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $reference;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(SalesChannel $channel, string $direction, string $kind, string $status, string $message, ?string $reference = null)
    {
        [$this->channel, $this->direction, $this->kind, $this->status, $this->message, $this->reference] = [$channel, $direction, mb_substr($kind, 0, 32), $status, mb_substr($message, 0, 500), $reference === null ? null : mb_substr($reference, 0, 80)];
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getDirection(): string { return $this->direction; }
    public function getKind(): string { return $this->kind; }
    public function getStatus(): string { return $this->status; }
    public function getMessage(): string { return $this->message; }
    public function getReference(): ?string { return $this->reference; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
