<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Forecast of uncommitted cost still to come on a cost code; null returns to the default (rest of the budget). */
final class CostForecastInput
{
    public function __construct(
        public readonly ?string $forecast_to_complete = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
