<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Tender plan, submission or result, depending on the route. */
final class TenderInput
{
    public function __construct(
        #[Assert\Choice(choices: ['EUR', 'GBP', 'USD'])]
        public readonly ?string $currency = null,
        public readonly ?string $submission_deadline = null,
        public readonly ?string $bid_bond = null,
        public readonly ?string $bid_bond_expiry = null,
        #[Assert\Positive]
        public readonly ?int $estimate_id = null,
        #[Assert\Choice(choices: ['won', 'lost', 'withdrawn'])]
        public readonly ?string $result = null,
        #[Assert\Length(max: 500)]
        public readonly ?string $reason = null,
        public readonly ?string $winning_price = null,
    ) {
    }

    /** @return array<string, mixed> the given fields only (null means "not given") */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
