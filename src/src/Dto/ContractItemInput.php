<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Original contract (bill) item: a lump sum (amount) or measured (unit, quantity, rate; amount = quantity × rate). */
final class ContractItemInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 32)]
        public readonly ?string $code = null,
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public readonly ?string $description = null,
        public readonly ?string $amount = null,
        #[Assert\Positive]
        public readonly ?int $cost_code_id = null,
        #[Assert\Length(max: 16)]
        public readonly ?string $unit = null,
        public readonly ?string $quantity = null,
        public readonly ?string $rate = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
