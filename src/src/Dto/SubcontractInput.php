<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Subcontract agreement; on update only title, scope, value and status=closed apply. */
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
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
