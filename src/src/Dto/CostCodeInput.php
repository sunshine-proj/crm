<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Cost code with its original budget. */
final class CostCodeInput
{
    public function __construct(
        #[Assert\Length(max: 32)]
        public readonly ?string $code = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $name = null,
        public readonly ?string $budget = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
