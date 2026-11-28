<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Construction contract of a project; amounts and dates are validated by ContractService. */
final class ConstructionContractInput
{
    public function __construct(
        #[Assert\Choice(choices: ['EUR', 'GBP', 'USD'])]
        public readonly ?string $currency = null,
        public readonly ?string $retention_percent = null,
        #[Assert\Length(max: 16)]
        public readonly ?string $tax_code = null,
        #[Assert\Length(max: 120)]
        public readonly ?string $client_reference = null,
        public readonly ?string $practical_completion_date = null,
        public readonly ?string $defects_liability_end_date = null,
        public readonly ?string $advance_amount = null,
        public readonly ?string $advance_recovery_percent = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
