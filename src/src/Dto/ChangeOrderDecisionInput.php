<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Approve or reject a submitted change order. */
final class ChangeOrderDecisionInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Choice(choices: ['approved', 'rejected'])]
        public readonly ?string $decision = null,
        #[Assert\Length(max: 500)]
        public readonly ?string $comment = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
