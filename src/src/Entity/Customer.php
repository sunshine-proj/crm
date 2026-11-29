<?php

namespace App\Entity;

use App\Repository\CustomerRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A person who buys online. Guests are matched by email; a customer linked to a business client is a B2B account and
 * its orders bill that client. Marketing consent holds the latest decision (history in ConsentRecord). Erasure
 * replaces the personal data and keeps the row, so orders and invoices the law requires stay intact.
 */
#[ORM\Entity(repositoryClass: CustomerRepository::class)]
#[ORM\Table(name: 'customer')]
#[ORM\UniqueConstraint(name: 'uniq_customer_email', columns: ['email'])]
class Customer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $name;

    #[ORM\Column(length: 180)]
    private string $email;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $phone = null;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Client $client = null;

    /** Set once the customer has a storefront account; until then the customer is a guest. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $passwordHash = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $marketingConsent = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $consentChangedAt = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $consentSource = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $erasedAt = null;

    /** The erasure request's reference (for example a ticket number), kept as proof of why the data went. */
    #[ORM\Column(length: 500, nullable: true)]
    private ?string $erasureReference = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name, string $email)
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->rename($name, $email, null);
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getEmail(): string { return $this->email; }
    public function getPhone(): ?string { return $this->phone; }
    public function getClient(): ?Client { return $this->client; }
    public function isGuest(): bool { return $this->passwordHash === null; }
    public function getPasswordHash(): ?string { return $this->passwordHash; }
    public function hasMarketingConsent(): bool { return $this->marketingConsent; }
    public function getConsentChangedAt(): ?\DateTimeImmutable { return $this->consentChangedAt; }
    public function getConsentSource(): ?string { return $this->consentSource; }
    public function isErased(): bool { return $this->erasedAt !== null; }
    public function getErasedAt(): ?\DateTimeImmutable { return $this->erasedAt; }
    public function getErasureReference(): ?string { return $this->erasureReference; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function isBusiness(): bool { return $this->client !== null; }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function rename(string $name, string $email, ?string $phone): static
    {
        $this->guardErased();
        [$name, $email] = [trim($name), self::normalizeEmail($email)];
        $phone = $phone === null || trim($phone) === '' ? null : trim($phone);
        if ($name === '' || mb_strlen($name) > 180) {
            throw new \InvalidArgumentException('Give the customer\'s name in up to 180 characters.');
        }
        if (mb_strlen($email) > 180 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Give the customer\'s email address.');
        }
        if ($phone !== null && preg_match('/^\+?[0-9 ()\/.-]{4,40}$/D', $phone) !== 1) {
            throw new \InvalidArgumentException('The phone number has 4 to 40 digits, spaces, dashes or brackets, optionally starting with +.');
        }
        [$this->name, $this->email, $this->phone] = [$name, $email, $phone];
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /** Links the customer to a business client (B2B account) or unlinks it (null). */
    public function linkTo(?Client $client): static
    {
        $this->guardErased();
        $this->client = $client;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function setPasswordHash(?string $hash): static
    {
        $this->guardErased();
        $this->passwordHash = $hash;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function decideConsent(bool $granted, string $source, \DateTimeImmutable $at): static
    {
        $this->guardErased();
        $this->marketingConsent = $granted;
        $this->consentChangedAt = $at;
        $this->consentSource = $source;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /** Replaces every personal detail; the row stays so orders keep their customer. */
    public function erase(\DateTimeImmutable $at, string $reference): static
    {
        $this->guardErased();
        $this->erasureReference = $reference;
        $this->name = 'Erased customer';
        $this->email = sprintf('erased-%d@erased.invalid', (int) $this->id);
        $this->phone = null;
        $this->passwordHash = null;
        $this->marketingConsent = false;
        $this->consentSource = 'erasure';
        $this->consentChangedAt = $at;
        $this->erasedAt = $at;
        $this->updatedAt = $at;

        return $this;
    }

    private function guardErased(): void
    {
        if ($this->erasedAt !== null) {
            throw new \DomainException('This customer\'s data was erased; nothing about the customer can change.');
        }
    }
}
