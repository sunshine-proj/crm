<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Subcontractor claim, cumulative to date. */
final class SubcontractClaimInput
{
    public function __construct(
        public readonly ?string $period_end = null,
        public readonly ?string $claimed_cumulative = null,
        #[Assert\Length(max: 80)]
        public readonly ?string $supplier_reference = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
