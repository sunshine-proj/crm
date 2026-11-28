<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** A company cost code template (name and code/name lines), or the template to apply to a project. */
final class CostCodeTemplateInput
{
    /** @param list<array{code?: mixed, name?: mixed}>|null $lines */
    public function __construct(
        #[Assert\Length(max: 120)]
        public readonly ?string $name = null,
        #[Assert\Count(max: 300)]
        public readonly ?array $lines = null,
        #[Assert\Positive]
        public readonly ?int $template_id = null,
    ) {
    }
}
