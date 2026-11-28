<?php

namespace App\Entity;

use App\Repository\EquipmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A machine or piece of plant, owned or hired. It sits in the yard or on one project, carries an hours meter, a
 * service date and an inspection certificate, and is charged out to projects at an internal hourly rate. Hired
 * equipment has a supplier, a hire rate and a planned off-hire date.
 */
#[ORM\Entity(repositoryClass: EquipmentRepository::class)]
#[ORM\Table(name: 'equipment')]
#[ORM\UniqueConstraint(name: 'uniq_equipment_code', columns: ['code'])]
class Equipment
{
    public const OWNERSHIP = ['owned', 'hired'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 80)]
    private string $category;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $serialNumber = null;

    #[ORM\Column(length: 8)]
    private string $ownership;

    #[ORM\Column(length: 3)]
    private string $currency;

    /** Internal charge-out rate per operating hour. */
    #[ORM\Column(type: Types::BIGINT)]
    private int $chargeRateMinor;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Supplier $hireSupplier = null;

    /** Hire rate per day, for hired equipment. */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $hireRateMinor = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $onHireDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $plannedOffHireDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $offHiredOn = null;

    #[ORM\ManyToOne(targetEntity: Project::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Project $currentProject = null;

    /** Hours meter in tenths of an hour. */
    #[ORM\Column]
    private int $meterTenths = 0;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $nextServiceDate = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $inspectionValidUntil = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $responsible = null;

    #[ORM\Column]
    private bool $retired = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $code, string $name, string $category, string $ownership, string $currency, int $chargeRateMinor)
    {
        if (!in_array($ownership, self::OWNERSHIP, true)) {
            throw new \InvalidArgumentException('Ownership must be owned or hired.');
        }
        $this->ownership = $ownership;
        $this->currency = $currency;
        $this->createdAt = new \DateTimeImmutable();
        $this->describe($code, $name, $category, null, $chargeRateMinor);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getCategory(): string { return $this->category; }
    public function getSerialNumber(): ?string { return $this->serialNumber; }
    public function getOwnership(): string { return $this->ownership; }
    public function isHired(): bool { return $this->ownership === 'hired'; }
    public function getCurrency(): string { return $this->currency; }
    public function getChargeRateMinor(): int { return $this->chargeRateMinor; }
    public function getHireSupplier(): ?Supplier { return $this->hireSupplier; }
    public function getHireRateMinor(): ?int { return $this->hireRateMinor; }
    public function getOnHireDate(): ?\DateTimeImmutable { return $this->onHireDate; }
    public function getPlannedOffHireDate(): ?\DateTimeImmutable { return $this->plannedOffHireDate; }
    public function getOffHiredOn(): ?\DateTimeImmutable { return $this->offHiredOn; }
    public function isOnHire(): bool { return $this->isHired() && $this->onHireDate !== null && $this->offHiredOn === null; }
    public function getCurrentProject(): ?Project { return $this->currentProject; }
    public function getMeterTenths(): int { return $this->meterTenths; }
    public function getNextServiceDate(): ?\DateTimeImmutable { return $this->nextServiceDate; }
    public function getInspectionValidUntil(): ?\DateTimeImmutable { return $this->inspectionValidUntil; }
    public function getResponsible(): ?User { return $this->responsible; }
    public function isRetired(): bool { return $this->retired; }
    public function status(): string
    {
        return match (true) {
            $this->retired => 'retired',
            $this->isHired() && $this->offHiredOn !== null => 'off_hired',
            $this->currentProject !== null => 'on_project',
            default => 'available',
        };
    }

    public function describe(string $code, string $name, string $category, ?string $serialNumber, int $chargeRateMinor): static
    {
        $code = trim($code);
        $name = trim($name);
        $category = trim($category);
        $serialNumber = $serialNumber !== null && trim($serialNumber) !== '' ? trim($serialNumber) : null;
        if ($code === '' || mb_strlen($code) > 32 || $name === '' || mb_strlen($name) > 255 || $category === '' || mb_strlen($category) > 80 || ($serialNumber !== null && mb_strlen($serialNumber) > 80)) {
            throw new \InvalidArgumentException('Equipment needs a code (up to 32 characters), a name and a category.');
        }
        if ($chargeRateMinor < 0 || $chargeRateMinor > 100_000_000) {
            throw new \InvalidArgumentException('The charge-out rate must be between 0 and 1000000.00 per hour.');
        }
        $this->code = $code;
        $this->name = $name;
        $this->category = $category;
        $this->serialNumber = $serialNumber;
        $this->chargeRateMinor = $chargeRateMinor;

        return $this;
    }

    public function hire(Supplier $supplier, int $dailyRateMinor, \DateTimeImmutable $onHire, ?\DateTimeImmutable $plannedOffHire): static
    {
        if (!$this->isHired()) {
            throw new \DomainException('Only hired equipment has hire terms.');
        }
        if ($this->offHiredOn !== null) {
            throw new \DomainException('The equipment has been off-hired.');
        }
        if ($dailyRateMinor < 0 || ($plannedOffHire !== null && $plannedOffHire < $onHire)) {
            throw new \InvalidArgumentException('The hire needs a non-negative daily rate and an off-hire date on or after the on-hire date.');
        }
        $this->hireSupplier = $supplier;
        $this->hireRateMinor = $dailyRateMinor;
        $this->onHireDate = $onHire;
        $this->plannedOffHireDate = $plannedOffHire;

        return $this;
    }

    public function offHire(\DateTimeImmutable $on): static
    {
        if (!$this->isOnHire()) {
            throw new \DomainException('Only equipment on hire can be off-hired.');
        }
        if ($on < $this->onHireDate) {
            throw new \InvalidArgumentException('The off-hire date cannot be before the on-hire date.');
        }
        $this->offHiredOn = $on;
        $this->currentProject = null;

        return $this;
    }

    public function maintain(?\DateTimeImmutable $nextService, ?\DateTimeImmutable $inspectionValidUntil, ?User $responsible): static
    {
        $this->nextServiceDate = $nextService;
        $this->inspectionValidUntil = $inspectionValidUntil;
        $this->responsible = $responsible;

        return $this;
    }

    public function assignTo(?Project $project): static
    {
        if ($this->retired || ($this->isHired() && $this->offHiredOn !== null)) {
            throw new \DomainException('Retired or off-hired equipment cannot be assigned.');
        }
        $this->currentProject = $project;

        return $this;
    }

    /** Advances the hours meter; readings never go backwards. */
    public function readMeter(int $tenths): static
    {
        if ($tenths < $this->meterTenths) {
            throw new \InvalidArgumentException('The hours meter cannot go backwards.');
        }
        $this->meterTenths = $tenths;

        return $this;
    }

    public function retire(): static
    {
        if ($this->isOnHire()) {
            throw new \DomainException('Off-hire the equipment before retiring it.');
        }
        $this->retired = true;
        $this->currentProject = null;

        return $this;
    }
}
