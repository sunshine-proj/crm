<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Cost code a task or expense is charged to; null removes the allocation. */
final class CostAllocationInput
{
    public function __construct(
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
