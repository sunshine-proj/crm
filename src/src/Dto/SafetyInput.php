<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Safety and quality records: inductions, talks, permits, incidents, actions, templates, inspections; only given fields are read. */
final class SafetyInput
{
    public function __construct(
        #[Assert\Length(max: 24)]
        public readonly ?string $kind = null,
        #[Assert\Length(max: 16)]
        public readonly ?string $action = null,
        public readonly ?string $record_date = null,
        #[Assert\Length(max: 255)]
        public readonly ?string $subject = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $party = null,
        /** @var list<string>|null */
        #[Assert\Count(max: 200)]
        public readonly ?array $attendees = null,
        public readonly ?string $permit_type = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $location = null,
        public readonly ?string $valid_from = null,
        public readonly ?string $valid_until = null,
        #[Assert\Choice(choices: ['closed', 'cancelled'])]
        public readonly ?string $outcome = null,
        #[Assert\Length(max: 500)]
        public readonly ?string $note = null,
        public readonly ?string $severity = null,
        public readonly ?string $occurred_at = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $description = null,
        #[Assert\Length(max: 5000)]
        public readonly ?string $root_cause = null,
        #[Assert\Length(max: 10000)]
        public readonly ?string $findings = null,
        #[Assert\Positive]
        public readonly ?int $assignee_id = null,
        public readonly ?string $due_date = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $name = null,
        public readonly ?string $discipline = null,
        #[Assert\Length(max: 120)]
        public readonly ?string $stage = null,
        /** @var list<string>|null */
        #[Assert\Count(max: 100)]
        public readonly ?array $questions = null,
        public readonly ?bool $active = null,
        #[Assert\Positive]
        public readonly ?int $template_id = null,
        public readonly ?string $inspection_date = null,
        /** @var list<array<string, mixed>>|null */
        #[Assert\Count(max: 100)]
        public readonly ?array $answers = null,
        #[Assert\Length(max: 180)]
        public readonly ?string $signed_by = null,
        public readonly ?bool $raise_defects = null,
    ) {
    }

    /** @return array<string, mixed> given fields only */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null);
    }
}
