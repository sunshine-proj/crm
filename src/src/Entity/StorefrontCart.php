<?php

namespace App\Entity;

use App\Repository\StorefrontCartRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A storefront shopping cart: lines by product with quantities only (prices are always taken from the channel at the
 * moment the cart is priced), an optional discount code and destination country. The storefront holds a random
 * token; only its hash is stored. Carts expire after seven days without change and check out once.
 */
#[ORM\Entity(repositoryClass: StorefrontCartRepository::class)]
#[ORM\Table(name: 'storefront_cart')]
#[ORM\UniqueConstraint(name: 'uniq_storefront_cart_token', columns: ['token_hash'])]
class StorefrontCart
{
    public const MAX_LINES = 50;
    public const LIFETIME = '+7 days';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private SalesChannel $channel;

    #[ORM\Column(length: 64)]
    private string $tokenHash;

    /** @var list<array{product_id: int, quantity: int}> */
    #[ORM\Column(type: Types::JSON)]
    private array $lines = [];

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $promotionCode = null;

    #[ORM\Column(length: 2, nullable: true)]
    private ?string $country = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $shippingMethod = null;

    #[ORM\OneToOne(targetEntity: OnlineOrder::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OnlineOrder $order = null;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    /** @return array{0: self, 1: string} the cart and its token (given to the storefront once) */
    public static function open(SalesChannel $channel): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $cart = new self();
        [$cart->channel, $cart->tokenHash] = [$channel, self::hashOf($token)];
        $cart->touch();

        return [$cart, $token];
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): ?int { return $this->id; }
    public function getChannel(): SalesChannel { return $this->channel; }
    /** @return list<array{product_id: int, quantity: int}> */
    public function getLines(): array { return $this->lines; }
    public function getPromotionCode(): ?string { return $this->promotionCode; }
    public function getCountry(): ?string { return $this->country; }
    public function getShippingMethod(): ?string { return $this->shippingMethod; }
    public function getOrder(): ?OnlineOrder { return $this->order; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function isExpired(\DateTimeImmutable $now): bool { return $this->order === null && $this->expiresAt <= $now; }

    /** @param list<array{product_id: int, quantity: int}> $lines */
    public function fill(array $lines, ?string $promotionCode, ?string $country, ?string $shippingMethod): static
    {
        if ($this->order !== null) {
            throw new \DomainException('This cart was checked out; start a new one.');
        }
        if (count($lines) > self::MAX_LINES) {
            throw new \InvalidArgumentException(sprintf('A cart has at most %d lines.', self::MAX_LINES));
        }
        $country = $country === null || trim($country) === '' ? null : strtoupper(trim($country));
        if ($country !== null && preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            throw new \InvalidArgumentException('The country is a two-letter ISO code.');
        }
        [$this->lines, $this->promotionCode, $this->country, $this->shippingMethod] = [$lines, $promotionCode === null || trim($promotionCode) === '' ? null : mb_substr(trim($promotionCode), 0, 32), $country, $shippingMethod];
        $this->touch();

        return $this;
    }

    public function checkedOut(OnlineOrder $order): void
    {
        $this->order = $order;
        $this->updatedAt = new \DateTimeImmutable();
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
        $this->expiresAt = $this->updatedAt->modify(self::LIFETIME);
    }
}
