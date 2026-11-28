<?php

namespace App\Dto;

use App\Entity\SubcontractorDocument;
use Symfony\Component\Validator\Constraints as Assert;

/** Compliance document of a subcontractor (renewals are new records). */
final class SubcontractorDocumentInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Choice(choices: SubcontractorDocument::KINDS)]
        public readonly ?string $kind = null,
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        public readonly ?string $reference = null,
        public readonly ?string $valid_until = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
