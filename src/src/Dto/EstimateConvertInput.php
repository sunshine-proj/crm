<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Won estimate to import into the project's contract. */
final class EstimateConvertInput
{
    public function __construct(
        #[Assert\NotNull]
        #[Assert\Positive]
        public readonly ?int $estimate_id = null,
    ) {
    }

    /** @return array<string, mixed> the given fields only (null means "not given") */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
