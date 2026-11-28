<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Bill item priced either with rate or with build_up [{resource_id, quantity_per_unit}]. */
final class EstimateItemInput
{
    public function __construct(
        #[Assert\Length(max: 32)]
        public readonly ?string $code = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $description = null,
        #[Assert\Length(max: 16)]
        public readonly ?string $unit = null,
        public readonly ?string $quantity = null,
        #[Assert\Length(max: 32)]
        public readonly ?string $cost_code = null,
        public readonly ?string $rate = null,
        /** @var list<array<string, mixed>>|null */
        #[Assert\Count(max: 30)]
        public readonly ?array $build_up = null,
    ) {
    }

    /** @return array<string, mixed> the given fields only (null means "not given") */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
