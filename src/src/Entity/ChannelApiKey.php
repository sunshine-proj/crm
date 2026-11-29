<?php

namespace App\Entity;

use App\Repository\ChannelApiKeyRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A key a storefront uses to call the public storefront API for one channel. Only its SHA-256 hash is stored; the key
 * itself (ck_<prefix>_<secret>) is shown once when it is created. Revoked keys stop working at once.
 */
#[ORM\Entity(repositoryClass: ChannelApiKeyRepository::class)]
#[ORM\Table(name: 'channel_api_key')]
#[ORM\UniqueConstraint(name: 'uniq_channel_api_key_prefix', columns: ['prefix'])]
class ChannelApiKey
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SalesChannel $channel;

    #[ORM\Column(length: 80)]
    private string $label;

    #[ORM\Column(length: 12)]
    private string $prefix;

    #[ORM\Column(length: 64)]
    private string $hash;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    /** @return array{0: self, 1: string} the key and its plain value (shown once) */
    public static function issue(SalesChannel $channel, string $label): array
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 80) {
            throw new \InvalidArgumentException('Name the key (for example the storefront it is for) in up to 80 characters.');
        }
        $prefix = bin2hex(random_bytes(6));
        $plain = 'ck_'.$prefix.'_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $key = new self();
        [$key->channel, $key->label, $key->prefix, $key->hash, $key->createdAt] = [$channel, $label, $prefix, hash('sha256', $plain), new \DateTimeImmutable()];

        return [$key, $plain];
    }

    /** The prefix of a presented key, or null when it does not look like one. */
    public static function prefixOf(string $plain): ?string
    {
        return preg_match('/^ck_([a-f0-9]{12})_[A-Za-z0-9_-]{43}$/D', $plain, $match) === 1 ? $match[1] : null;
    }

    public function matches(string $plain): bool
    {
        return $this->revokedAt === null && hash_equals($this->hash, hash('sha256', $plain));
    }

    public function getId(): ?int { return $this->id; }
    public function getChannel(): SalesChannel { return $this->channel; }
    public function getLabel(): string { return $this->label; }
    public function getPrefix(): string { return $this->prefix; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastUsedAt(): ?\DateTimeImmutable { return $this->lastUsedAt; }
    public function getRevokedAt(): ?\DateTimeImmutable { return $this->revokedAt; }

    public function touch(\DateTimeImmutable $at): void
    {
        $this->lastUsedAt = $at;
    }

    public function revoke(): void
    {
        $this->revokedAt ??= new \DateTimeImmutable();
    }
}
