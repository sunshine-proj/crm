<?php

namespace App\Entity;

use App\Repository\FulfilmentPartnerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A logistics provider (3PL) or a dropshipping supplier that runs one of the warehouses: orders reserved there are
 * sent to it (signed requests through the outbox), and it sends back signed shipment confirmations and stock levels.
 */
#[ORM\Entity(repositoryClass: FulfilmentPartnerRepository::class)]
#[ORM\Table(name: 'fulfilment_partner')]
#[ORM\UniqueConstraint(name: 'uniq_fulfilment_partner_code', columns: ['code'])]
#[ORM\UniqueConstraint(name: 'uniq_fulfilment_partner_warehouse', columns: ['warehouse_id'])]
class FulfilmentPartner
{
    public const KINDS = ['3pl', 'dropship'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 12)]
    private string $kind;

    #[ORM\OneToOne(targetEntity: Warehouse::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Warehouse $warehouse;

    #[ORM\Column(length: 500)]
    private string $url;

    #[ORM\Column(type: Types::TEXT)]
    private string $sealedSecret;

    #[ORM\Column(length: 4)]
    private string $secretHint;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    public function __construct(string $code, string $name, string $kind, Warehouse $warehouse, string $url, string $sealedSecret, string $hint)
    {
        $this->warehouse = $warehouse;
        $this->define($code, $name, $kind, $url, true);
        $this->rotate($sealedSecret, $hint);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getKind(): string { return $this->kind; }
    public function getWarehouse(): Warehouse { return $this->warehouse; }
    public function getUrl(): string { return $this->url; }
    public function getSealedSecret(): string { return $this->sealedSecret; }
    public function getSecretHint(): string { return $this->secretHint; }
    public function isActive(): bool { return $this->active; }

    public function define(string $code, string $name, string $kind, string $url, bool $active): static
    {
        [$code, $name, $url] = [strtoupper(trim($code)), trim($name), trim($url)];
        if (preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('Partner code: up to 32 letters, digits, dashes or underscores.');
        }
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Name the partner in up to 120 characters.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Kind must be 3pl or dropship.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || mb_strlen($url) > 500) {
            throw new \InvalidArgumentException('The partner endpoint is an https:// address without credentials.');
        }
        [$this->code, $this->name, $this->kind, $this->url, $this->active] = [$code, $name, $kind, $url, $active];

        return $this;
    }

    public function rotate(string $sealedSecret, string $hint): static
    {
        [$this->sealedSecret, $this->secretHint] = [$sealedSecret, mb_substr($hint, -4)];

        return $this;
    }
}
