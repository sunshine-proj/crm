<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** A bond or guarantee under the client contract, or its closing (returned or called). */
final class ContractBondInput
{
    public function __construct(
        #[Assert\Length(max: 24)]
        public readonly ?string $kind = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $issuer = null,
        #[Assert\Length(max: 120)]
        public readonly ?string $reference = null,
        public readonly ?string $amount = null,
        public readonly ?string $issued_on = null,
        public readonly ?string $expires_on = null,
        #[Assert\Choice(choices: ['returned', 'called'])]
        public readonly ?string $status = null,
        public readonly ?string $closed_on = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
