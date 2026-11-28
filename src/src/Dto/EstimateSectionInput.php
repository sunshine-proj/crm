<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Bill section; inherit_markups=true drops its own markups. */
final class EstimateSectionInput
{
    public function __construct(
        #[Assert\Length(max: 32)]
        public readonly ?string $code = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $title = null,
        /** @var array<string, string>|null */
        public readonly ?array $markups = null,
        public readonly ?bool $inherit_markups = null,
    ) {
    }

    /** @return array<string, mixed> the given fields only (null means "not given") */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
