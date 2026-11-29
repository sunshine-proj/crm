<?php

namespace App\Service\Promotion;

use App\Entity\Customer;
use App\Entity\OnlineOrder;
use App\Entity\Promotion;
use App\Entity\PromotionRedemption;
use App\Entity\SalesChannel;
use App\Repository\PromotionRedemptionRepository;
use App\Repository\PromotionRepository;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OrderTotals;
use App\Service\Module\ModuleGate;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Works out the discount of an order from the running automatic promotions and at most one discount code, on the
 * server (the storefront and manual entry never send an amount). Amounts are integer minor units on the prices as
 * charged; percentages round half up; the total discount never exceeds the goods. Redeeming re-checks the usage limits
 * under the promotion row lock, so a code limited to 100 uses is never used 101 times.
 */
final class PromotionEngine
{
    public function __construct(
        private readonly PromotionRepository $promotions,
        private readonly PromotionRedemptionRepository $redemptions,
        private readonly ModuleGate $modules,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->modules->isEnabled('promotions');
    }

    /**
     * @param list<array{product_id: int, quantity: int, unit_price_minor: int}> $lines
     * @return array{discount_minor: int, free_shipping: bool, code: ?string, applied: list<array{promotion: Promotion, amount_minor: int}>}
     */
    public function evaluate(SalesChannel $channel, array $lines, ?string $code, ?Customer $customer, \DateTimeImmutable $moment): array
    {
        $result = ['discount_minor' => 0, 'free_shipping' => false, 'code' => null, 'applied' => []];
        if (!$this->isEnabled()) {
            if ($code !== null && trim($code) !== '') {
                throw new EcommerceRefused('Discount codes are not in use.');
            }

            return $result;
        }
        $currency = $channel->getCurrency();
        $goods = array_sum(array_map(static fn (array $line): int => $line['quantity'] * $line['unit_price_minor'], $lines));
        $candidates = array_values(array_filter($this->promotions->findBy(['code' => null, 'active' => true], ['id' => 'ASC']), fn (Promotion $promotion): bool => $promotion->runsFor($channel, $currency, $moment) && $promotion->hasUsesLeft() && $this->customerMayUse($promotion, $customer) && $goods >= ($promotion->getMinimumMinor() ?? 0)));
        if ($code !== null && trim($code) !== '') {
            $promotion = $this->promotions->findOneBy(['code' => Promotion::normalizeCode($code)]);
            if ($promotion === null || !$promotion->runsFor($channel, $currency, $moment)) {
                throw EcommerceRefused::invalid('This discount code is not valid for this order.');
            }
            if (!$promotion->hasUsesLeft() || !$this->customerMayUse($promotion, $customer)) {
                throw new EcommerceRefused('This discount code has been used up.');
            }
            if ($goods < ($promotion->getMinimumMinor() ?? 0)) {
                throw new EcommerceRefused(sprintf('This discount code needs an order of at least %d.%02d %s.', intdiv((int) $promotion->getMinimumMinor(), 100), (int) $promotion->getMinimumMinor() % 100, $promotion->getCurrency()));
            }
            $candidates[] = $promotion;
            $result['code'] = $promotion->getCode();
        }
        foreach ($candidates as $promotion) {
            $amount = $this->amountOf($promotion, $lines);
            if ($promotion->getKind() === 'free_shipping') {
                $result['free_shipping'] = true;
            }
            $amount = min($amount, $goods - $result['discount_minor']);
            $result['discount_minor'] += $amount;
            $result['applied'][] = ['promotion' => $promotion, 'amount_minor' => $amount];
        }

        return $result;
    }

    /**
     * Records the uses for the order, checking the limits again under the promotion row locks. Must run inside the
     * transaction that stores the order.
     *
     * @param list<array{promotion: Promotion, amount_minor: int}> $applied
     */
    public function redeem(array $applied, OnlineOrder $order, ?Customer $customer): void
    {
        foreach ($applied as ['promotion' => $promotion, 'amount_minor' => $amount]) {
            $this->entityManager->lock($promotion, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($promotion);
            if (!$this->customerMayUse($promotion, $customer)) {
                throw new EcommerceRefused(sprintf('Promotion %s has been used up for this customer.', $promotion->getCode() ?? $promotion->getName()));
            }
            EcommerceRefused::guard(static fn () => $promotion->redeem());
            $this->entityManager->persist(new PromotionRedemption($promotion, $order, $customer, $amount));
        }
    }

    public function releaseFor(OnlineOrder $order): void
    {
        foreach ($this->redemptions->findBy(['order' => $order, 'released' => false]) as $redemption) {
            $this->entityManager->lock($redemption->getPromotion(), LockMode::PESSIMISTIC_WRITE);
            $redemption->release();
        }
    }

    /** @param list<array{product_id: int, quantity: int, unit_price_minor: int}> $lines */
    private function amountOf(Promotion $promotion, array $lines): int
    {
        $scope = $promotion->getProductIds();
        $eligible = array_values(array_filter($lines, static fn (array $line): bool => $scope === [] || in_array($line['product_id'], $scope, true)));
        $subtotal = array_sum(array_map(static fn (array $line): int => $line['quantity'] * $line['unit_price_minor'], $eligible));

        return match ($promotion->getKind()) {
            'percentage' => OrderTotals::taxOn($subtotal, (int) $promotion->getPercentBp()),
            'fixed' => min((int) $promotion->getAmountMinor(), $subtotal),
            'free_shipping' => 0,
            'buy_x_get_y' => $this->cheapestFree($eligible, (int) $promotion->getBuyQuantity(), (int) $promotion->getGetQuantity()),
        };
    }

    /**
     * For every X + Y eligible units bought, the Y cheapest are free.
     *
     * @param list<array{product_id: int, quantity: int, unit_price_minor: int}> $eligible
     */
    private function cheapestFree(array $eligible, int $buy, int $get): int
    {
        $units = 0;
        $prices = [];
        foreach ($eligible as $line) {
            $units += $line['quantity'];
            $prices[] = [$line['unit_price_minor'], $line['quantity']];
        }
        $free = intdiv($units, $buy + $get) * $get;
        usort($prices, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $amount = 0;
        foreach ($prices as [$price, $quantity]) {
            $take = min($free, $quantity);
            $amount += $take * $price;
            $free -= $take;
        }

        return $amount;
    }

    private function customerMayUse(Promotion $promotion, ?Customer $customer): bool
    {
        if ($promotion->getPerCustomerLimit() === null || $customer === null || $customer->getId() === null) {
            return true;
        }

        return $this->redemptions->count(['promotion' => $promotion, 'customer' => $customer, 'released' => false]) < $promotion->getPerCustomerLimit();
    }
}
