<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Cost database entry; on update only given fields change. */
final class CostResourceInput
{
    public function __construct(
        #[Assert\Length(max: 32)]
        public readonly ?string $code = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $name = null,
        #[Assert\Choice(choices: ['material', 'labour', 'equipment', 'subcontract'])]
        public readonly ?string $kind = null,
        #[Assert\Length(max: 16)]
        public readonly ?string $unit = null,
        public readonly ?string $unit_price = null,
        #[Assert\Choice(choices: ['EUR', 'GBP', 'USD'])]
        public readonly ?string $currency = null,
        public readonly ?string $wastage_percent = null,
        public readonly ?string $price_date = null,
        #[Assert\Positive]
        public readonly ?int $product_id = null,
        #[Assert\Positive]
        public readonly ?int $supplier_id = null,
        public readonly ?bool $active = null,
    ) {
    }

    /** @return array<string, mixed> the given fields only (null means "not given") */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
