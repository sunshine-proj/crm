<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Daily site diary entry. */
final class SiteDiaryInput
{
    public function __construct(
        public readonly ?string $entry_date = null,
        #[Assert\Length(max: 120)]
        public readonly ?string $weather = '',
        /** @var list<array<string, mixed>> */
        #[Assert\Count(max: 50)]
        public readonly array $workforce = [],
        public readonly ?string $equipment = '',
        public readonly ?string $deliveries = '',
        public readonly ?string $work_done = '',
        public readonly ?string $delays = '',
        public readonly ?string $visitors = '',
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
