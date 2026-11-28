<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Warranty claim, or an action on it (accept, reject, fix). */
final class WarrantyClaimInput
{
    public function __construct(
        #[Assert\Choice(choices: ['accept', 'reject', 'fix'])]
        public readonly ?string $action = null,
        public readonly ?string $reported_on = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $reported_by = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $location = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $description = null,
        #[Assert\Positive]
        public readonly ?int $supplier_id = null,
        #[Assert\Length(max: 2000)]
        public readonly ?string $reason = null,
        #[Assert\Length(max: 2000)]
        public readonly ?string $resolution = null,
        public readonly ?string $fixed_on = null,
        public readonly ?string $remedy_cost = null,
    ) {
    }

    /** @return array<string, mixed> given fields only */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
