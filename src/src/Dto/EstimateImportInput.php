<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** CSV text to import into a draft estimate. */
final class EstimateImportInput
{
    public function __construct(
        #[Assert\NotBlank]
        public readonly ?string $csv = null,
    ) {
    }

    /** @return array<string, mixed> the given fields only (null means "not given") */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
