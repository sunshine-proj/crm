<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Change order (variation); revenue and cost line amounts may be negative. */
final class ChangeOrderInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        public readonly ?string $title = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $description = '',
        #[Assert\Choice(choices: ['client_instruction', 'contractor_claim'])]
        public readonly ?string $origin = 'client_instruction',
        public readonly ?string $revenue = '0',
        /** @var list<array<string, mixed>> */
        #[Assert\Count(max: 50)]
        public readonly array $cost_lines = [],
        #[Assert\Range(min: -3650, max: 3650)]
        public readonly ?int $time_impact_days = 0,
        #[Assert\Length(max: 120)]
        public readonly ?string $client_reference = null,
        /** @var list<array<string, mixed>>|null priced like bill items; null leaves the lines unchanged */
        #[Assert\Count(max: 100)]
        public readonly ?array $priced_lines = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
