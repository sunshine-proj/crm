<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Payment application claims: cumulative amount per contract item; items not given keep the previously certified amount. */
final class PaymentApplicationInput
{
    public function __construct(
        public readonly ?string $period_end = null,
        /** @var list<array<string, mixed>> */
        #[Assert\Count(max: 500)]
        public readonly array $lines = [],
        /** Value of materials delivered to site, not yet built in (current, not cumulative). */
        public readonly ?string $materials_on_site = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
