<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Original contract (bill) item. */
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
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
