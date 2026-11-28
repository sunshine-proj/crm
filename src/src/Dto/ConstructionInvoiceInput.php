<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Dates of the draft invoice created from a certificate. */
final class ConstructionInvoiceInput
{
    public function __construct(
        public readonly ?string $invoice_date = null,
        public readonly ?string $due_date = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
