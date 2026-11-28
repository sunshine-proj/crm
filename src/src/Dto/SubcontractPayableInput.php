<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Vendor bill for an approved subcontractor claim; the reference defaults to the claim's subcontractor reference. */
final class SubcontractPayableInput
{
    public function __construct(
        #[Assert\Length(max: 80)]
        public readonly ?string $vendor_reference = null,
        public readonly ?string $bill_date = null,
        public readonly ?string $due_date = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
