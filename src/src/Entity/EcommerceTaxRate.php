<?php

namespace App\Entity;

use App\Repository\EcommerceTaxRateRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Which tax code online orders use outside the domestic case: the destination VAT of an EU country (One-Stop Shop
 * and Import One-Stop Shop), the zero-rated reverse charge for EU businesses, and the zero-rated export outside the
 * EU. The codes themselves (and their rates) are the tax codes finance keeps under Finance.
 */
#[ORM\Entity(repositoryClass: EcommerceTaxRateRepository::class)]
#[ORM\Table(name: 'ecommerce_tax_rate')]
#[ORM\UniqueConstraint(name: 'uniq_ecommerce_tax_rate', columns: ['kind', 'country'])]
class EcommerceTaxRate
{
    public const KINDS = ['destination', 'reverse_charge', 'export'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $kind;

    /** Destination country for kind destination; empty for the other kinds (one row each). */
    #[ORM\Column(length: 2)]
    private string $country;

    #[ORM\ManyToOne(targetEntity: TaxCode::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private TaxCode $taxCode;

    public function __construct(string $kind, string $country, TaxCode $taxCode)
    {
        $country = strtoupper(trim($country));
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Kind must be one of '.implode(', ', self::KINDS).'.');
        }
        if ($kind === 'destination' && !in_array($country, TaxTreatmentRules::EU_COUNTRIES, true)) {
            throw new \InvalidArgumentException('Destination VAT applies to EU member states (two-letter code, GR for Greece).');
        }
        if ($kind !== 'destination') {
            $country = '';
            if ($taxCode->getRateBasisPoints() !== 0) {
                throw new \InvalidArgumentException('Reverse charge and export use a zero-rate tax code.');
            }
        }
        [$this->kind, $this->country] = [$kind, $country];
        $this->use($taxCode);
    }

    public function getId(): ?int { return $this->id; }
    public function getKind(): string { return $this->kind; }
    public function getCountry(): string { return $this->country; }
    public function getTaxCode(): TaxCode { return $this->taxCode; }

    public function use(TaxCode $taxCode): static
    {
        if ($this->kind !== 'destination' && $taxCode->getRateBasisPoints() !== 0) {
            throw new \InvalidArgumentException('Reverse charge and export use a zero-rate tax code.');
        }
        $this->taxCode = $taxCode;

        return $this;
    }
}
