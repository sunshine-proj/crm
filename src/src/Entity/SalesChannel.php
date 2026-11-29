<?php

namespace App\Entity;

use App\Repository\SalesChannelRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where online orders come from: the own webshop, a shop platform or a marketplace. Orders of a channel are billed to
 * its client account (for example "Webshop customers"); the person who ordered is kept on each online order. Stock
 * is reserved in the channel's warehouse. Prices are net, like sales orders.
 */
#[ORM\Entity(repositoryClass: SalesChannelRepository::class)]
#[ORM\Table(name: 'sales_channel')]
#[ORM\UniqueConstraint(name: 'uniq_sales_channel_code', columns: ['code'])]
class SalesChannel
{
    public const KINDS = ['own_webshop', 'platform', 'marketplace'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(length: 3)]
    private string $currency;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Client $client;

    #[ORM\ManyToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    #[ORM\Column(options: ['default' => false])]
    private bool $allowBackorders = false;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $code, string $name, string $kind, string $currency, Client $client, Warehouse $warehouse)
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->define($code, $name, $kind, $currency, $client, $warehouse, false, true);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getKind(): string { return $this->kind; }
    public function getCurrency(): string { return $this->currency; }
    public function getClient(): Client { return $this->client; }
    public function getWarehouse(): Warehouse { return $this->warehouse; }
    public function allowsBackorders(): bool { return $this->allowBackorders; }
    public function isActive(): bool { return $this->active; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function define(string $code, string $name, string $kind, string $currency, Client $client, Warehouse $warehouse, bool $allowBackorders, bool $active): static
    {
        [$code, $name, $currency] = [strtoupper(trim($code)), trim($name), strtoupper(trim($currency))];
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/', $code)) {
            throw new \InvalidArgumentException('Channel code: up to 32 letters, digits, dashes or underscores.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Name the channel in up to 120 characters.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Channel kind must be one of '.implode(', ', self::KINDS).'.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException('Currency must be a three-letter code.');
        }
        if (!$warehouse->isActive()) {
            throw new \InvalidArgumentException('The channel needs an active warehouse.');
        }
        [$this->code, $this->name, $this->kind, $this->currency, $this->client, $this->warehouse, $this->allowBackorders, $this->active] = [$code, $name, $kind, $currency, $client, $warehouse, $allowBackorders, $active];

        return $this;
    }
}
