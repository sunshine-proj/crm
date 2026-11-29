<?php

namespace App\Entity;

use App\Repository\ProviderEventRepository;
use Doctrine\ORM\Mapping as ORM;

/** A webhook event received from a payment provider, kept by its id so that every event is processed once. */
#[ORM\Entity(repositoryClass: ProviderEventRepository::class)]
#[ORM\Table(name: 'provider_event')]
#[ORM\UniqueConstraint(name: 'uniq_provider_event', columns: ['provider', 'event_id'])]
class ProviderEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $provider;

    #[ORM\Column(length: 120)]
    private string $eventId;

    #[ORM\Column(length: 80)]
    private string $type;

    /** processed, ignored or failed */
    #[ORM\Column(length: 12)]
    private string $outcome;

    #[ORM\Column(length: 255)]
    private string $message;

    #[ORM\Column]
    private \DateTimeImmutable $receivedAt;

    public function __construct(string $provider, string $eventId, string $type, string $outcome, string $message)
    {
        [$this->provider, $this->eventId, $this->type, $this->outcome, $this->message] = [$provider, mb_substr($eventId, 0, 120), mb_substr($type, 0, 80), $outcome, mb_substr($message, 0, 255)];
        $this->receivedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getProvider(): string { return $this->provider; }
    public function getEventId(): string { return $this->eventId; }
    public function getType(): string { return $this->type; }
    public function getOutcome(): string { return $this->outcome; }
    public function getMessage(): string { return $this->message; }
    public function getReceivedAt(): \DateTimeImmutable { return $this->receivedAt; }
}
