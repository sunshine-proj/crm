<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Punch list item; edit replaces title, description, location, responsible subcontractor and due date. */
final class PunchItemInput
{
    public function __construct(
        #[Assert\Choice(choices: ['edit', 'ready', 'close', 'reopen'])]
        public readonly ?string $action = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $title = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $description = '',
        #[Assert\Length(max: 180)]
        public readonly ?string $location = null,
        #[Assert\Positive]
        public readonly ?int $supplier_id = null,
        public readonly ?string $due_date = null,
        #[Assert\Length(max: 5000)]
        public readonly ?string $evidence = null,
        #[Assert\Length(max: 2000)]
        public readonly ?string $reason = null,
        #[Assert\Positive]
        public readonly ?int $drawing_id = null,
        public readonly ?string $pin_x = null,
        public readonly ?string $pin_y = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
