<?php

namespace App\Entity;

use App\Repository\WebhookEndpointRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where a channel's events go: the shop platform or storefront backend receives signed POSTs (X-Crm-Signature,
 * HMAC-SHA256 over "timestamp.body" with this endpoint's secret, stored encrypted) for the events it subscribes to.
 */
#[ORM\Entity(repositoryClass: WebhookEndpointRepository::class)]
#[ORM\Table(name: 'webhook_endpoint')]
class WebhookEndpoint
{
    public const EVENTS = ['order.created', 'order.paid', 'order.cancelled', 'order.shipped', 'order.dispatched', 'order.delivered', 'stock.changed', 'price.changed', 'shipment.tracking', 'refund.created', 'gift_card.issued'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SalesChannel $channel;

    #[ORM\Column(length: 500)]
    private string $url;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $events = [];

    #[ORM\Column(type: Types::TEXT)]
    private string $sealedSecret;

    #[ORM\Column(length: 4)]
    private string $secretHint;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<mixed> $events */
    public function __construct(SalesChannel $channel, string $url, array $events, string $sealedSecret, string $secretHint)
    {
        $this->channel = $channel;
        $this->createdAt = new \DateTimeImmutable();
        $this->configure($url, $events, true);
        $this->rotate($sealedSecret, $secretHint);
    }

    public function getId(): ?int { return $this->id; }
    public function getChannel(): SalesChannel { return $this->channel; }
    public function getUrl(): string { return $this->url; }
    /** @return list<string> */
    public function getEvents(): array { return $this->events; }
    public function getSealedSecret(): string { return $this->sealedSecret; }
    public function getSecretHint(): string { return $this->secretHint; }
    public function isActive(): bool { return $this->active; }
    public function wants(string $event): bool { return $this->active && in_array($event, $this->events, true); }

    /** @param list<mixed> $events */
    public function configure(string $url, array $events, bool $active): static
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || mb_strlen($url) > 500) {
            throw new \InvalidArgumentException('The endpoint is an https:// address of up to 500 characters, without credentials.');
        }
        $events = array_values(array_unique(array_filter($events, 'is_string')));
        if ($events === [] || array_diff($events, self::EVENTS) !== []) {
            throw new \InvalidArgumentException('Choose the events from: '.implode(', ', self::EVENTS).'.');
        }
        [$this->url, $this->events, $this->active] = [$url, $events, $active];

        return $this;
    }

    public function rotate(string $sealedSecret, string $hint): static
    {
        [$this->sealedSecret, $this->secretHint] = [$sealedSecret, mb_substr($hint, -4)];

        return $this;
    }
}
