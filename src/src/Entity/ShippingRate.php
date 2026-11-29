<?php

namespace App\Entity;

use App\Repository\ShippingRateRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The price of a shipping method for a zone (destination countries; none listed means everywhere), a parcel weight
 * band and an order value band. The cheapest rate that fits is charged; a rate of 0 is free shipping.
 */
#[ORM\Entity(repositoryClass: ShippingRateRepository::class)]
#[ORM\Table(name: 'shipping_rate')]
class ShippingRate
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ShippingMethod::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ShippingMethod $method;

    /** @var list<string> ISO country codes; empty for every country */
    #[ORM\Column(type: Types::JSON)]
    private array $countries = [];

    #[ORM\Column(options: ['default' => 0])]
    private int $minWeightGrams = 0;

    #[ORM\Column(nullable: true)]
    private ?int $maxWeightGrams = null;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $minOrderMinor = 0;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $maxOrderMinor = null;

    #[ORM\Column(type: Types::BIGINT)]
    private int $priceMinor;

    #[ORM\Column(length: 3)]
    private string $currency;

    /**
     * @param list<mixed> $countries
     */
    public function __construct(ShippingMethod $method, array $countries, int $minWeightGrams, ?int $maxWeightGrams, int $minOrderMinor, ?int $maxOrderMinor, int $priceMinor, string $currency)
    {
        $clean = [];
        foreach ($countries as $country) {
            $country = is_string($country) ? strtoupper(trim($country)) : '';
            if (preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
                throw new \InvalidArgumentException('Countries are two-letter ISO codes.');
            }
            $clean[] = $country;
        }
        if ($minWeightGrams < 0 || ($maxWeightGrams !== null && $maxWeightGrams <= $minWeightGrams)) {
            throw new \InvalidArgumentException('The weight band runs from a non-negative weight to a larger one.');
        }
        if ($minOrderMinor < 0 || ($maxOrderMinor !== null && $maxOrderMinor <= $minOrderMinor)) {
            throw new \InvalidArgumentException('The order value band runs from a non-negative amount to a larger one.');
        }
        if ($priceMinor < 0) {
            throw new \InvalidArgumentException('A shipping price cannot be negative.');
        }
        if (preg_match('/^[A-Z]{3}$/D', strtoupper($currency)) !== 1) {
            throw new \InvalidArgumentException('Give the rate currency.');
        }
        [$this->method, $this->countries, $this->minWeightGrams, $this->maxWeightGrams, $this->minOrderMinor, $this->maxOrderMinor, $this->priceMinor, $this->currency] = [$method, array_values(array_unique($clean)), $minWeightGrams, $maxWeightGrams, $minOrderMinor, $maxOrderMinor, $priceMinor, strtoupper($currency)];
    }

    public function getId(): ?int { return $this->id; }
    public function getMethod(): ShippingMethod { return $this->method; }
    /** @return list<string> */
    public function getCountries(): array { return $this->countries; }
    public function getMinWeightGrams(): int { return $this->minWeightGrams; }
    public function getMaxWeightGrams(): ?int { return $this->maxWeightGrams; }
    public function getMinOrderMinor(): int { return $this->minOrderMinor; }
    public function getMaxOrderMinor(): ?int { return $this->maxOrderMinor; }
    public function getPriceMinor(): int { return $this->priceMinor; }
    public function getCurrency(): string { return $this->currency; }

    public function fits(?string $country, int $weightGrams, int $orderMinor, string $currency): bool
    {
        return $this->currency === $currency
            && ($this->countries === [] || ($country !== null && in_array(strtoupper($country), $this->countries, true)))
            && $weightGrams >= $this->minWeightGrams && ($this->maxWeightGrams === null || $weightGrams < $this->maxWeightGrams)
            && $orderMinor >= $this->minOrderMinor && ($this->maxOrderMinor === null || $orderMinor < $this->maxOrderMinor);
    }
}
