<?php

namespace App\Entity;

use App\Repository\PromotionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A discount code (code set) or an automatic promotion (no code) for online orders: a percentage or fixed amount off
 * the eligible goods, free shipping, or buy X get Y free (the cheapest eligible units are free). It can be limited to
 * products, one channel, a minimum order, a validity window, a total number of uses and uses per customer.
 */
#[ORM\Entity(repositoryClass: PromotionRepository::class)]
#[ORM\Table(name: 'promotion')]
#[ORM\UniqueConstraint(name: 'uniq_promotion_code', columns: ['code'])]
class Promotion
{
    public const KINDS = ['percentage', 'fixed', 'free_shipping', 'buy_x_get_y'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $code = null;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 16)]
    private string $kind;

    /** Percentage off in basis points (1500 = 15 %). */
    #[ORM\Column(nullable: true)]
    private ?int $percentBp = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $amountMinor = null;

    /** Currency of the fixed amount and the minimum order; the promotion applies only to orders in it. */
    #[ORM\Column(length: 3, nullable: true)]
    private ?string $currency = null;

    #[ORM\Column(nullable: true)]
    private ?int $buyQuantity = null;

    #[ORM\Column(nullable: true)]
    private ?int $getQuantity = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $minimumMinor = null;

    /** @var list<int> products the promotion applies to; empty means all */
    #[ORM\Column(type: Types::JSON)]
    private array $productIds = [];

    #[ORM\ManyToOne(targetEntity: SalesChannel::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?SalesChannel $channel = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $validUntil = null;

    #[ORM\Column(nullable: true)]
    private ?int $usageLimit = null;

    #[ORM\Column(nullable: true)]
    private ?int $perCustomerLimit = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $timesUsed = 0;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, mixed> $terms see define() */
    public function __construct(string $name, string $kind, array $terms)
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->define($name, $kind, $terms);
    }

    public function getId(): ?int { return $this->id; }
    public function getCode(): ?string { return $this->code; }
    public function getName(): string { return $this->name; }
    public function getKind(): string { return $this->kind; }
    public function getPercentBp(): ?int { return $this->percentBp; }
    public function getAmountMinor(): ?int { return $this->amountMinor; }
    public function getCurrency(): ?string { return $this->currency; }
    public function getBuyQuantity(): ?int { return $this->buyQuantity; }
    public function getGetQuantity(): ?int { return $this->getQuantity; }
    public function getMinimumMinor(): ?int { return $this->minimumMinor; }
    /** @return list<int> */
    public function getProductIds(): array { return $this->productIds; }
    public function getChannel(): ?SalesChannel { return $this->channel; }
    public function getValidFrom(): ?\DateTimeImmutable { return $this->validFrom; }
    public function getValidUntil(): ?\DateTimeImmutable { return $this->validUntil; }
    public function getUsageLimit(): ?int { return $this->usageLimit; }
    public function getPerCustomerLimit(): ?int { return $this->perCustomerLimit; }
    public function getTimesUsed(): int { return $this->timesUsed; }
    public function isActive(): bool { return $this->active; }
    public function isAutomatic(): bool { return $this->code === null; }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * @param array{code?: ?string, percent_bp?: ?int, amount_minor?: ?int, currency?: ?string, buy_quantity?: ?int, get_quantity?: ?int, minimum_minor?: ?int, product_ids?: list<int>, channel?: ?SalesChannel, valid_from?: ?\DateTimeImmutable, valid_until?: ?\DateTimeImmutable, usage_limit?: ?int, per_customer_limit?: ?int, active?: bool} $terms
     */
    public function define(string $name, string $kind, array $terms): static
    {
        $name = trim($name);
        $code = isset($terms['code']) && trim((string) $terms['code']) !== '' ? self::normalizeCode((string) $terms['code']) : null;
        if ($name === '' || mb_strlen($name) > 120) {
            throw new \InvalidArgumentException('Name the promotion in up to 120 characters.');
        }
        if ($code !== null && preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('A discount code has 3 to 32 letters, digits, dashes or underscores.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Kind must be one of '.implode(', ', self::KINDS).'.');
        }
        $percent = $terms['percent_bp'] ?? null;
        $amount = $terms['amount_minor'] ?? null;
        $currency = isset($terms['currency']) && $terms['currency'] !== null ? strtoupper(trim((string) $terms['currency'])) : null;
        [$buy, $get] = [$terms['buy_quantity'] ?? null, $terms['get_quantity'] ?? null];
        $minimum = $terms['minimum_minor'] ?? null;
        if ($kind === 'percentage' && (!is_int($percent) || $percent < 1 || $percent > 10000)) {
            throw new \InvalidArgumentException('A percentage discount is more than 0 % and at most 100 %.');
        }
        if ($kind === 'fixed' && (!is_int($amount) || $amount < 1)) {
            throw new \InvalidArgumentException('A fixed discount needs a positive amount.');
        }
        if (($kind === 'fixed' || $minimum !== null) && ($currency === null || preg_match('/^[A-Z]{3}$/D', $currency) !== 1)) {
            throw new \InvalidArgumentException('Give the currency of the amount.');
        }
        if ($kind === 'buy_x_get_y' && (!is_int($buy) || !is_int($get) || $buy < 1 || $get < 1 || $buy > 100 || $get > 100)) {
            throw new \InvalidArgumentException('Buy X get Y needs whole numbers from 1 to 100 for X and Y.');
        }
        if ($minimum !== null && (!is_int($minimum) || $minimum < 0)) {
            throw new \InvalidArgumentException('The minimum order cannot be negative.');
        }
        [$from, $until] = [$terms['valid_from'] ?? null, $terms['valid_until'] ?? null];
        if ($from !== null && $until !== null && $until <= $from) {
            throw new \InvalidArgumentException('The promotion ends after it starts.');
        }
        foreach (['usage_limit', 'per_customer_limit'] as $limit) {
            if (($terms[$limit] ?? null) !== null && (!is_int($terms[$limit]) || $terms[$limit] < 1)) {
                throw new \InvalidArgumentException('Usage limits are positive whole numbers (leave them empty for no limit).');
            }
        }
        $products = array_values(array_unique(array_filter($terms['product_ids'] ?? [], 'is_int')));
        if ($kind === 'buy_x_get_y' && $products === []) {
            throw new \InvalidArgumentException('Buy X get Y applies to chosen products.');
        }
        $this->name = $name;
        $this->code = $code;
        $this->kind = $kind;
        $this->percentBp = $kind === 'percentage' ? $percent : null;
        $this->amountMinor = $kind === 'fixed' ? $amount : null;
        $this->currency = $currency;
        $this->buyQuantity = $kind === 'buy_x_get_y' ? $buy : null;
        $this->getQuantity = $kind === 'buy_x_get_y' ? $get : null;
        $this->minimumMinor = $minimum;
        $this->productIds = $products;
        $this->channel = $terms['channel'] ?? null;
        $this->validFrom = $from;
        $this->validUntil = $until;
        $this->usageLimit = $terms['usage_limit'] ?? null;
        $this->perCustomerLimit = $terms['per_customer_limit'] ?? null;
        $this->active = ($terms['active'] ?? true) === true;

        return $this;
    }

    /** Whether the promotion runs at that moment on that channel in that currency (limits are checked separately). */
    public function runsFor(SalesChannel $channel, string $currency, \DateTimeImmutable $moment): bool
    {
        return $this->active
            && ($this->channel === null || $this->channel->getId() === $channel->getId())
            && ($this->currency === null || $this->currency === $currency)
            && ($this->validFrom === null || $this->validFrom <= $moment)
            && ($this->validUntil === null || $moment < $this->validUntil);
    }

    public function hasUsesLeft(): bool
    {
        return $this->usageLimit === null || $this->timesUsed < $this->usageLimit;
    }

    public function redeem(): void
    {
        if (!$this->hasUsesLeft()) {
            throw new \DomainException(sprintf('Promotion %s has been used up.', $this->code ?? $this->name));
        }
        ++$this->timesUsed;
    }

    public function release(): void
    {
        $this->timesUsed = max(0, $this->timesUsed - 1);
    }
}
