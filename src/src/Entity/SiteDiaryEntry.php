<?php

namespace App\Entity;

use App\Repository\SiteDiaryEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The daily site record of a construction project: weather, workforce on site by trade and company, equipment,
 * deliveries, work done, delays and visitors. One entry per project and day; it is locked once signed off.
 */
#[ORM\Entity(repositoryClass: SiteDiaryEntryRepository::class)]
#[ORM\Table(name: 'site_diary_entry')]
#[ORM\UniqueConstraint(name: 'uniq_site_diary_project_date', columns: ['project_id', 'entry_date'])]
class SiteDiaryEntry
{
    public const TEXT_FIELDS = ['equipment', 'deliveries', 'work_done', 'delays', 'visitors'];
    public const MAX_TEXT = 5_000;
    public const MAX_WORKFORCE_ROWS = 50;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $entryDate;

    #[ORM\Column(length: 120)]
    private string $weather = '';

    /** @var list<array{trade: string, company: string, headcount: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $workforce = [];

    /** @var array<string, string> free-text sections keyed by TEXT_FIELDS */
    #[ORM\Column(type: Types::JSON)]
    private array $sections = [];

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $author;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?User $signedOffBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $signedOffAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Project $project, \DateTimeImmutable $entryDate, User $author)
    {
        $this->project = $project;
        $this->entryDate = $entryDate;
        $this->author = $author;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getEntryDate(): \DateTimeImmutable { return $this->entryDate; }
    public function getWeather(): string { return $this->weather; }
    /** @return list<array{trade: string, company: string, headcount: int}> */
    public function getWorkforce(): array { return $this->workforce; }
    public function getHeadcount(): int { return array_sum(array_column($this->workforce, 'headcount')); }
    public function getSection(string $name): string { return $this->sections[$name] ?? ''; }
    public function getAuthor(): User { return $this->author; }
    public function getSignedOffBy(): ?User { return $this->signedOffBy; }
    public function getSignedOffAt(): ?\DateTimeImmutable { return $this->signedOffAt; }
    public function isSignedOff(): bool { return $this->signedOffAt !== null; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /**
     * @param list<array{trade: string, company: string, headcount: int}> $workforce
     * @param array<string, string> $sections
     */
    public function record(string $weather, array $workforce, array $sections): static
    {
        if ($this->isSignedOff()) {
            throw new \DomainException('A signed-off diary entry cannot be changed.');
        }
        $weather = trim($weather);
        if (mb_strlen($weather) > 120) {
            throw new \InvalidArgumentException('Weather is limited to 120 characters.');
        }
        if (count($workforce) > self::MAX_WORKFORCE_ROWS) {
            throw new \InvalidArgumentException(sprintf('Record at most %d workforce rows.', self::MAX_WORKFORCE_ROWS));
        }
        foreach ($workforce as $row) {
            if (trim($row['trade']) === '' || mb_strlen($row['trade']) > 80 || mb_strlen($row['company']) > 120 || $row['headcount'] < 1 || $row['headcount'] > 10_000) {
                throw new \InvalidArgumentException('Each workforce row needs a trade (up to 80 characters), an optional company and a headcount from 1 to 10000.');
            }
        }
        $clean = [];
        foreach ($sections as $name => $text) {
            if (!in_array($name, self::TEXT_FIELDS, true)) {
                throw new \InvalidArgumentException(sprintf('Unknown diary section "%s".', $name));
            }
            if (mb_strlen($text) > self::MAX_TEXT) {
                throw new \InvalidArgumentException(sprintf('Each diary section is limited to %d characters.', self::MAX_TEXT));
            }
            if (trim($text) !== '') {
                $clean[$name] = trim($text);
            }
        }
        $this->weather = $weather;
        $this->workforce = array_map(static fn (array $row): array => ['trade' => trim($row['trade']), 'company' => trim($row['company']), 'headcount' => $row['headcount']], $workforce);
        $this->sections = $clean;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function signOff(User $by): static
    {
        if ($this->isSignedOff()) {
            throw new \DomainException('The diary entry is already signed off.');
        }
        if ($this->weather === '' && $this->workforce === [] && $this->sections === []) {
            throw new \DomainException('An empty diary entry cannot be signed off.');
        }
        $this->signedOffBy = $by;
        $this->signedOffAt = new \DateTimeImmutable();
        $this->updatedAt = $this->signedOffAt;

        return $this;
    }
}
