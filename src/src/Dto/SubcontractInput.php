<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Subcontract agreement; on update title, scope, value, required documents, terms, cost split and status=closed apply. */
final class SubcontractInput
{
    public function __construct(
        #[Assert\Positive]
        public readonly ?int $project_id = null,
        #[Assert\Positive]
        public readonly ?int $supplier_id = null,
        #[Assert\Positive]
        public readonly ?int $cost_code_id = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $title = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $scope = null,
        public readonly ?string $value = null,
        public readonly ?string $retention_percent = null,
        /** @var list<string>|null */
        #[Assert\Count(max: 10)]
        public readonly ?array $required_documents = null,
        #[Assert\Choice(choices: ['active', 'closed'])]
        public readonly ?string $status = null,
        #[Assert\Range(min: 0, max: 365)]
        public readonly ?int $payment_terms_days = null,
        public readonly ?string $start_date = null,
        public readonly ?string $end_date = null,
        /** @var list<array{cost_code_id: int, value: string}>|null */
        #[Assert\Count(max: 50)]
        public readonly ?array $cost_split = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
