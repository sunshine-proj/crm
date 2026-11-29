<?php

namespace App\Entity;

use App\Repository\ShippingMethodRepository;
use Doctrine\ORM\Mapping as ORM;

/** A way of delivering offered at checkout (for example "Standard" by the manual carrier), priced by its rates. */
#[ORM\Entity(repositoryClass: ShippingMethodRepository::class)]
#[ORM\Table(name: 'shipping_method')]
#[ORM\UniqueConstraint(name: 'uniq_shipping_method_code', columns: ['code'])]
class ShippingMethod
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 32)]
    private string $carrier;

    /** Offered on this channel only; null for every channel. */
    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?SalesChannel $channel = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    public function __construct(string $code, string $name, string $carrier, ?SalesChannel $channel)
    {
        $this->define($code, $name, $carrier, $channel, true, 0);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getCarrier(): string { return $this->carrier; }
    public function getChannel(): ?SalesChannel { return $this->channel; }
    public function isActive(): bool { return $this->active; }
    public function getPosition(): int { return $this->position; }

    public function define(string $code, string $name, string $carrier, ?SalesChannel $channel, bool $active, int $position): static
    {
        [$code, $name] = [strtolower(trim($code)), trim($name)];
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('Method code: up to 32 lower-case letters, digits, dashes or underscores.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Name the shipping method in up to 120 characters.');
        }
        [$this->code, $this->name, $this->carrier, $this->channel, $this->active, $this->position] = [$code, $name, $carrier, $channel, $active, max(0, min(1000, $position))];

        return $this;
    }
}
