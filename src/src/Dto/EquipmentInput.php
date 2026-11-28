<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Equipment register entry, usage log or running cost, depending on the route; only given fields are read. */
final class EquipmentInput
{
    public function __construct(
        #[Assert\Length(max: 32)]
        public readonly ?string $code = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $name = null,
        #[Assert\Length(max: 80)]
        public readonly ?string $category = null,
        #[Assert\Length(max: 80)]
        public readonly ?string $serial_number = null,
        #[Assert\Choice(choices: ['owned', 'hired'])]
        public readonly ?string $ownership = null,
        #[Assert\Choice(choices: ['EUR', 'GBP', 'USD'])]
        public readonly ?string $currency = null,
        public readonly ?string $charge_rate = null,
        #[Assert\Positive]
        public readonly ?int $hire_supplier_id = null,
        public readonly ?string $hire_rate = null,
        public readonly ?string $on_hire_date = null,
        public readonly ?string $planned_off_hire_date = null,
        public readonly ?string $off_hire_date = null,
        public readonly ?string $next_service_date = null,
        public readonly ?string $inspection_valid_until = null,
        #[Assert\Positive]
        public readonly ?int $responsible_id = null,
        public readonly ?string $meter_hours = null,
        #[Assert\Positive]
        public readonly ?int $project_id = null,
        #[Assert\Positive]
        public readonly ?int $cost_code_id = null,
        public readonly ?string $work_date = null,
        public readonly ?string $hours = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $note = null,
        #[Assert\Choice(choices: ['fuel', 'repair', 'maintenance', 'hire'])]
        public readonly ?string $kind = null,
        public readonly ?string $cost_date = null,
        public readonly ?string $amount = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $description = null,
    ) {
    }

    /** @return array<string, mixed> given fields only */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
