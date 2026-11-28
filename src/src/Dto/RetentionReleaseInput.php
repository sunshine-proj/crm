<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Release of held client retention, invoiced as a draft. */
final class RetentionReleaseInput
{
    public function __construct(
        public readonly ?string $amount = null,
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public readonly ?string $reason = null,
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
