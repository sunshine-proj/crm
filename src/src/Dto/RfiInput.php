<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Request for information; on actions only the fields of that action are read. */
final class RfiInput
{
    public function __construct(
        #[Assert\Choice(choices: ['edit', 'answer', 'close', 'reopen'])]
        public readonly ?string $action = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $subject = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $question = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $addressed_to = null,
        public readonly ?string $due_date = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $answer = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $answered_by = null,
        public readonly ?string $answered_on = null,
        #[Assert\Length(max: 2000)]
        public readonly ?string $reason = null,
        #[Assert\Positive]
        public readonly ?int $drawing_id = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
