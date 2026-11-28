<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Certificate of a payment application; items not given are certified as claimed. */
final class CertificationInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 80)]
        public readonly ?string $certificate_reference = null,
        #[Assert\NotBlank]
        #[Assert\Length(max: 180)]
        public readonly ?string $certifier_name = null,
        public readonly ?string $certified_on = null,
        /** @var list<array<string, mixed>> */
        #[Assert\Count(max: 500)]
        public readonly array $lines = [],
        /** Materials on site as certified; default: as claimed. */
        public readonly ?string $materials_on_site = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
