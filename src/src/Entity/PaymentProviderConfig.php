<?php

namespace App\Entity;

use App\Repository\PaymentProviderConfigRepository;
use Doctrine\ORM\Mapping as ORM;

/** Credentials of a payment provider (Stripe): the publishable key, and the secret and webhook keys encrypted. */
#[ORM\Entity(repositoryClass: PaymentProviderConfigRepository::class)]
#[ORM\Table(name: 'payment_provider_config')]
#[ORM\UniqueConstraint(name: 'uniq_payment_provider_config', columns: ['provider'])]
class PaymentProviderConfig
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 16)]
    private string $provider;

    #[ORM\Column(length: 255)]
    private string $publishableKey;

    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::TEXT)]
    private string $sealedSecretKey;

    #[ORM\Column(length: 4)]
    private string $secretKeyHint;

    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::TEXT)]
    private string $sealedWebhookSecret;

    #[ORM\Column(length: 4)]
    private string $webhookSecretHint;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column(length: 180)]
    private string $updatedBy;

    public function __construct(string $provider)
    {
        $this->provider = $provider;
    }

    public function getProvider(): string { return $this->provider; }
    public function getPublishableKey(): string { return $this->publishableKey; }
    public function getSealedSecretKey(): string { return $this->sealedSecretKey; }
    public function getSealedWebhookSecret(): string { return $this->sealedWebhookSecret; }
    public function getSecretKeyHint(): string { return $this->secretKeyHint; }
    public function getWebhookSecretHint(): string { return $this->webhookSecretHint; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): string { return $this->updatedBy; }
    public function isLive(): bool { return str_starts_with($this->publishableKey, 'pk_live_'); }

    public function configure(string $publishableKey, string $sealedSecretKey, string $secretKey, string $sealedWebhookSecret, string $webhookSecret, string $actor): static
    {
        if (preg_match('/^pk_(test|live)_[A-Za-z0-9]{8,240}$/D', $publishableKey) !== 1) {
            throw new \InvalidArgumentException('The publishable key starts with pk_test_ or pk_live_.');
        }
        if (preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{8,240}$/D', $secretKey) !== 1) {
            throw new \InvalidArgumentException('The secret key starts with sk_ or rk_ (a restricted key).');
        }
        if (preg_match('/^whsec_[A-Za-z0-9]{8,240}$/D', $webhookSecret) !== 1) {
            throw new \InvalidArgumentException('The webhook signing secret starts with whsec_.');
        }
        if (str_contains($publishableKey, '_live_') !== str_contains($secretKey, '_live_')) {
            throw new \InvalidArgumentException('The publishable and secret keys must both be test keys or both be live keys.');
        }
        [$this->publishableKey, $this->sealedSecretKey, $this->secretKeyHint, $this->sealedWebhookSecret, $this->webhookSecretHint] = [$publishableKey, $sealedSecretKey, substr($secretKey, -4), $sealedWebhookSecret, substr($webhookSecret, -4)];
        $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = $actor;

        return $this;
    }
}
