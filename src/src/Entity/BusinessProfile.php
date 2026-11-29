<?php

namespace App\Entity;

use App\Repository\BusinessProfileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Whether a business profile is switched on for this installation, and which modules switching it on turned on, so
 * switching it off again turns off only those (and never modules an administrator had turned on). No row: off.
 */
#[ORM\Entity(repositoryClass: BusinessProfileRepository::class)]
#[ORM\Table(name: 'business_profile')]
class BusinessProfile
{
    #[ORM\Id]
    #[ORM\Column(name: 'profile_key', length: 40)]
    private string $key;

    #[ORM\Column(options: ['default' => false])]
    private bool $active = false;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $addedModules = [];

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(length: 180)]
    private string $updatedBy;

    public function __construct(string $key, string $actor)
    {
        $this->key = $key;
        $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = $actor;
    }

    public function getKey(): string { return $this->key; }
    public function isActive(): bool { return $this->active; }
    /** @return list<string> */
    public function getAddedModules(): array { return $this->addedModules; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): string { return $this->updatedBy; }

    /** @param list<string> $addedModules */
    public function switchOn(array $addedModules, string $actor): void
    {
        $this->active = true;
        $this->addedModules = array_values($addedModules);
        $this->touch($actor);
    }

    public function switchOff(string $actor): void
    {
        $this->active = false;
        $this->addedModules = [];
        $this->touch($actor);
    }

    private function touch(string $actor): void
    {
        $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = mb_substr($actor, 0, 180);
    }
}
