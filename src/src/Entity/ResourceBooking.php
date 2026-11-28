<?php

namespace App\Entity;

use App\Repository\ResourceBookingRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Planned resources for a project in one week (Monday): a crew of a trade with a headcount, or a machine. Across
 * projects the bookings show demand per trade and machines booked twice in the same week.
 */
#[ORM\Entity(repositoryClass: ResourceBookingRepository::class)]
#[ORM\Table(name: 'resource_booking')]
#[ORM\Index(columns: ['week_start'], name: 'idx_resource_booking_week')]
class ResourceBooking
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Project $project;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $weekStart;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $trade = null;

    #[ORM\Column]
    private int $headcount = 0;

    #[ORM\ManyToOne(targetEntity: Equipment::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Equipment $equipment = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $note;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private User $createdBy;

    private function __construct(Project $project, \DateTimeImmutable $weekStart, ?string $note, User $createdBy)
    {
        if ($weekStart->format('N') !== '1') {
            throw new \InvalidArgumentException('Bookings are per week, starting on a Monday.');
        }
        $this->project = $project;
        $this->weekStart = $weekStart;
        $this->note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null;
        $this->createdBy = $createdBy;
    }

    public static function crew(Project $project, \DateTimeImmutable $weekStart, string $trade, int $headcount, ?string $note, User $by): self
    {
        $trade = trim($trade);
        if ($trade === '' || mb_strlen($trade) > 80 || $headcount < 1 || $headcount > 1_000) {
            throw new \InvalidArgumentException('A crew booking needs a trade and a headcount from 1 to 1000.');
        }
        $booking = new self($project, $weekStart, $note, $by);
        $booking->trade = $trade;
        $booking->headcount = $headcount;

        return $booking;
    }

    public static function machine(Project $project, \DateTimeImmutable $weekStart, Equipment $equipment, ?string $note, User $by): self
    {
        if ($equipment->isRetired()) {
            throw new \InvalidArgumentException('Retired equipment cannot be booked.');
        }
        $booking = new self($project, $weekStart, $note, $by);
        $booking->equipment = $equipment;

        return $booking;
    }

    public function getId(): ?int { return $this->id; }
    public function getProject(): Project { return $this->project; }
    public function getWeekStart(): \DateTimeImmutable { return $this->weekStart; }
    public function getTrade(): ?string { return $this->trade; }
    public function getHeadcount(): int { return $this->headcount; }
    public function getEquipment(): ?Equipment { return $this->equipment; }
    public function getNote(): ?string { return $this->note; }
    public function getCreatedBy(): User { return $this->createdBy; }
}
