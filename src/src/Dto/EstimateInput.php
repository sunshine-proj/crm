<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Estimate (new version when based_on_id is given); markups are percent strings. */
final class EstimateInput
{
    public function __construct(
        #[Assert\Length(max: 255)]
        public readonly ?string $title = null,
        #[Assert\Choice(choices: ['EUR', 'GBP', 'USD'])]
        public readonly ?string $currency = null,
        #[Assert\Positive]
        public readonly ?int $based_on_id = null,
        /** @var array<string, string>|null */
        public readonly ?array $markups = null,
    ) {
    }

    /** @return array<string, mixed> the given fields only (null means "not given") */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
