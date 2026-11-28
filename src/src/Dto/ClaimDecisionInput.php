<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Verification, approval or rejection of a subcontractor claim; amount is cumulative to date (default: as claimed or verified). */
final class ClaimDecisionInput
{
    public function __construct(
        public readonly ?string $amount = null,
        #[Assert\Length(max: 500)]
        public readonly ?string $comment = null,
        #[Assert\Length(max: 500)]
        public readonly ?string $override_reason = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
