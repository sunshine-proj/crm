<?php

namespace App\Entity;

use App\Repository\CustomerAddressRepository;
use Doctrine\ORM\Mapping as ORM;

/** A shipping or billing address of a customer; one of each kind may be the default. */
#[ORM\Entity(repositoryClass: CustomerAddressRepository::class)]
#[ORM\Table(name: 'customer_address')]
#[ORM\Index(columns: ['customer_id', 'kind'], name: 'idx_customer_address_customer')]
class CustomerAddress
{
    public const KINDS = ['shipping', 'billing'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Customer $customer;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(length: 180)]
    private string $name;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $company = null;

    #[ORM\Column(length: 180)]
    private string $line1;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $line2 = null;

    #[ORM\Column(length: 20)]
    private string $postalCode;

    #[ORM\Column(length: 120)]
    private string $city;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $region = null;

    #[ORM\Column(length: 2)]
    private string $country;

    #[ORM\Column(options: ['default' => false])]
    private bool $isDefault = false;

    public function __construct(Customer $customer, PostalAddress $address, string $kind)
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('An address is for shipping or billing.');
        }
        $this->customer = $customer;
        $this->kind = $kind;
        $this->change($address);
    }

    public function getId(): ?int { return $this->id; }
    public function getCustomer(): Customer { return $this->customer; }
    public function getKind(): string { return $this->kind; }
    public function isDefault(): bool { return $this->isDefault; }

    public function address(): PostalAddress
    {
        return new PostalAddress($this->name, $this->company, $this->line1, $this->line2, $this->postalCode, $this->city, $this->region, $this->country);
    }

    public function change(PostalAddress $address): static
    {
        [$this->name, $this->company, $this->line1, $this->line2, $this->postalCode, $this->city, $this->region, $this->country] = [$address->name, $address->company, $address->line1, $address->line2, $address->postalCode, $address->city, $address->region, $address->country];

        return $this;
    }

    public function setDefault(bool $isDefault): static
    {
        $this->isDefault = $isDefault;

        return $this;
    }
}
