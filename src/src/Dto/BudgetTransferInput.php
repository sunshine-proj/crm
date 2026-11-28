<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Request to move budget between two cost codes of a project. */
final class BudgetTransferInput
{
    public function __construct(
        #[Assert\Positive]
        public readonly ?int $from_cost_code_id = null,
        #[Assert\Positive]
        public readonly ?int $to_cost_code_id = null,
        public readonly ?string $amount = null,
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public readonly ?string $reason = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
