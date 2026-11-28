<?php

namespace App\Entity;

use App\Repository\SafetyRecordRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Site safety register entry of one of three kinds: an induction (a worker briefed for the site), a toolbox talk (a
 * topic and who attended) or a permit to work (hot work, confined space, work at height, excavation, electrical) that is
 * issued for a period and closed when the work is done. Kind-specific details are kept in typed fields.
 */
#[ORM\Entity(repositoryClass: SafetyRecordRepository::class)]
#[ORM\Table(name: 'safety_record')]
#[ORM\Index(columns: ['project_id', 'kind', 'record_date'], name: 'idx_safety_record_project')]
class SafetyRecord
{
    public const KINDS = ['induction', 'toolbox_talk', 'permit'];
    public const PERMIT_TYPES = ['hot_work', 'confined_space', 'work_at_height', 'excavation', 'electrical'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(length: 16)]
    private string $kind;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $recordDate;

    /** Induction: worker name; toolbox talk: topic; permit: work description. */
    #[ORM\Column(length: 255)]
    private string $subject;

    /** Induction: company; permit: issued to. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $party = null;

    /** @var list<string> toolbox talk attendees */
    #[ORM\Column(type: Types::JSON)]
    private array $attendees = [];

    #[ORM\Column(length: 24, nullable: true)]
    private ?string $permitType = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $location = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validUntil = null;

    /** Permit: issued, closed or cancelled; other kinds: recorded. */
    #[ORM\Column(length: 16)]
    private string $status;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $closingNote = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $recordedBy;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $closedBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $attendees */
    private function __construct(Project $project, string $kind, \DateTimeImmutable $recordDate, string $subject, User $recordedBy)
    {
        $subject = trim($subject);
        if ($subject === '' || mb_strlen($subject) > 255) {
            throw new \InvalidArgumentException('Give the worker, topic or work description (up to 255 characters).');
        }
        $this->project = $project;
        $this->kind = $kind;
        $this->recordDate = $recordDate;
        $this->subject = $subject;
        $this->recordedBy = $recordedBy;
        $this->status = $kind === 'permit' ? 'issued' : 'recorded';
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function induction(Project $project, \DateTimeImmutable $date, string $worker, string $company, User $by): self
    {
        $record = new self($project, 'induction', $date, $worker, $by);
        $record->party = self::optional($company, 180);

        return $record;
    }

    /** @param list<string> $attendees */
    public static function toolboxTalk(Project $project, \DateTimeImmutable $date, string $topic, array $attendees, User $by): self
    {
        $names = array_values(array_unique(array_filter(array_map(static fn (string $name): string => mb_substr(trim($name), 0, 120), $attendees), static fn (string $name): bool => $name !== '')));
        if ($names === [] || count($names) > 200) {
            throw new \InvalidArgumentException('A toolbox talk needs between 1 and 200 attendees.');
        }
        $record = new self($project, 'toolbox_talk', $date, $topic, $by);
        $record->attendees = $names;

        return $record;
    }

    public static function permit(Project $project, string $type, string $work, string $location, string $issuedTo, \DateTimeImmutable $from, \DateTimeImmutable $until, User $by): self
    {
        if (!in_array($type, self::PERMIT_TYPES, true)) {
            throw new \InvalidArgumentException('Permit type must be one of '.implode(', ', self::PERMIT_TYPES).'.');
        }
        if ($until <= $from || $until > $from->modify('+7 days')) {
            throw new \InvalidArgumentException('A permit is valid for up to seven days, ending after it starts.');
        }
        $record = new self($project, 'permit', $from->setTime(0, 0), $work, $by);
        $record->permitType = $type;
        $record->location = self::optional($location, 180) ?? throw new \InvalidArgumentException('Give the permit location.');
        $record->party = self::optional($issuedTo, 180) ?? throw new \InvalidArgumentException('Name who the permit is issued to.');
        $record->validFrom = $from;
        $record->validUntil = $until;

        return $record;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getKind(): string { return $this->kind; }
    public function getRecordDate(): \DateTimeImmutable { return $this->recordDate; }
    public function getSubject(): string { return $this->subject; }
    public function getParty(): ?string { return $this->party; }
    /** @return list<string> */
    public function getAttendees(): array { return $this->attendees; }
    public function getPermitType(): ?string { return $this->permitType; }
    public function getLocation(): ?string { return $this->location; }
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function getValidUntil(): ?\DateTimeImmutable { return $this->validUntil; }
    public function getStatus(): string { return $this->status; }
    public function getClosingNote(): ?string { return $this->closingNote; }
    public function getRecordedBy(): User { return $this->recordedBy; }
    public function getClosedBy(): ?User { return $this->closedBy; }
    public function isLiveAt(\DateTimeImmutable $moment): bool { return $this->status === 'issued' && $this->validFrom <= $moment && $this->validUntil >= $moment; }

    public function closePermit(string $outcome, string $note, User $by): static
    {
        if ($this->kind !== 'permit' || $this->status !== 'issued') {
            throw new \DomainException('Only an issued permit can be closed or cancelled.');
        }
        if (!in_array($outcome, ['closed', 'cancelled'], true)) {
            throw new \InvalidArgumentException('A permit is closed or cancelled.');
        }
        $this->status = $outcome;
        $this->closingNote = self::optional($note, 500) ?? throw new \InvalidArgumentException('Note how the area was left (or why the permit was cancelled).');
        $this->closedBy = $by;

        return $this;
    }

    private static function optional(string $value, int $max): ?string
    {
        $value = trim($value);
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException(sprintf('Text is limited to %d characters.', $max));
        }

        return $value === '' ? null : $value;
    }
}
