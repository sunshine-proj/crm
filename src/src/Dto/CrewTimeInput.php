<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Crew sheet: one work day, one description, minutes per worker (and optionally per task). */
final class CrewTimeInput
{
    public function __construct(
        public readonly ?string $work_date = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $description = null,
        #[Assert\Positive]
        public readonly ?int $task_id = null,
        public readonly bool $billable = false,
        /** @var list<array<string, mixed>> */
        #[Assert\Count(min: 1, max: 50)]
        public readonly array $rows = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
