<?php

namespace App\Service\Fulfilment;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/** The carriers parcels can be booked with; a carrier integration is a further Carrier service. */
final class CarrierRegistry
{
    /** @var array<string, Carrier> */
    private array $carriers = [];

    /** @param iterable<Carrier> $carriers */
    public function __construct(#[AutowireIterator(Carrier::class)] iterable $carriers)
    {
        foreach ($carriers as $carrier) {
            $this->carriers[$carrier->code()] = $carrier;
        }
    }

    public function get(string $code): Carrier
    {
        return $this->carriers[$code] ?? throw new \InvalidArgumentException(sprintf('Unknown carrier %s; use one of %s.', $code, implode(', ', array_keys($this->carriers))));
    }

    /** @return array<string, string> code => name */
    public function names(): array
    {
        return array_map(static fn (Carrier $carrier): string => $carrier->name(), $this->carriers);
    }
}
