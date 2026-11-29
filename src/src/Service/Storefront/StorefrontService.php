<?php

namespace App\Service\Storefront;

use App\Entity\CatalogImage;
use App\Entity\ChannelListing;
use App\Entity\OnlineOrder;
use App\Entity\Product;
use App\Entity\SalesChannel;
use App\Entity\StorefrontCart;
use App\Repository\CatalogImageRepository;
use App\Repository\ChannelListingRepository;
use App\Repository\ProductRepository;
use App\Repository\StorefrontCartRepository;
use App\Service\Ecommerce\EcommerceEvents;
use App\Service\Ecommerce\EcommerceRefused;
use App\Service\Ecommerce\OnlineOrderService;
use App\Service\Ecommerce\OrderTotals;
use App\Service\Ecommerce\TaxTreatment;
use App\Service\InvoiceMoney;
use App\Service\Promotion\PromotionEngine;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The public storefront of one channel: the published catalog with current prices and availability, carts priced on
 * the server (channel price at that moment, promotions, VAT for the destination, shipping), and checkout that turns a
 * cart into an online order with payment pending. Responses carry no data about other customers or internal costs.
 */
final class StorefrontService
{
    /** Availability is shown up to this number, so exact stock levels stay internal. */
    private const AVAILABILITY_CAP = 50;

    public function __construct(
        private readonly ChannelListingRepository $listings,
        private readonly CatalogImageRepository $images,
        private readonly ProductRepository $products,
        private readonly StorefrontCartRepository $carts,
        private readonly EcommerceEvents $events,
        private readonly PromotionEngine $promotions,
        private readonly TaxTreatment $tax,
        private readonly OrderTotals $totals,
        private readonly OnlineOrderService $orders,
        private readonly ShippingQuotes $shipping,
        private readonly \App\Service\Payments\PaymentService $payments,
        private readonly InvoiceMoney $money,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return list<array<string, mixed>> catalog items (or single products) with their published variants */
    public function catalog(SalesChannel $channel): array
    {
        $now = new \DateTimeImmutable();
        $groups = [];
        foreach ($this->listings->findBy(['channel' => $channel, 'published' => true], ['id' => 'ASC']) as $listing) {
            $product = $listing->getProduct();
            $item = $product->getCatalogItem();
            if (!$product->isActive() || ($item !== null && !$item->isActive())) {
                continue;
            }
            $key = $item !== null ? 'item-'.$item->getId() : 'product-'.$product->getId();
            $groups[$key] ??= $item !== null ? [
                'code' => $item->getCode(), 'name' => $item->getName(), 'description' => $item->getDescription(),
                'category' => $item->getCategory() === null ? null : ['code' => $item->getCategory()->getCode(), 'name' => $item->getCategory()->getName(), 'path' => $item->getCategory()->path()],
                'attributes' => $item->getAttributeNames(),
                'images' => array_map($this->image(...), $this->images->findBy(['item' => $item], ['position' => 'ASC', 'id' => 'ASC'])),
                'variants' => [],
            ] : ['code' => strtolower($product->getSku()), 'name' => $product->getName(), 'description' => (string) $product->getDescription(), 'category' => null, 'attributes' => [], 'images' => [], 'variants' => []];
            $groups[$key]['variants'][] = $this->variant($listing, $now);
        }

        return array_values($groups);
    }

    /**
     * Starts the payment of a checked-out cart's order (card: a Stripe client secret for the browser).
     *
     * @return array<string, mixed>|null
     */
    public function payment(OnlineOrder $order, mixed $method): ?array
    {
        if ($this->payments->methods() === [] || !is_string($method) || $order->getPaymentStatus() === 'paid') {
            return null;
        }

        return $this->payments->start($order, $method, 'storefront:'.$order->getChannel()->getCode());
    }

    public function due(OnlineOrder $order): int
    {
        return $this->payments->due($order);
    }

    /** @return list<string> */
    public function paymentMethods(): array
    {
        return $this->payments->methods();
    }

    /** @return array<string, mixed>|null */
    public function item(SalesChannel $channel, string $code): ?array
    {
        foreach ($this->catalog($channel) as $item) {
            if ($item['code'] === strtolower($code)) {
                return $item;
            }
        }

        return null;
    }

    /** A picture is public while its item has a product published on an active channel. */
    public function publicImage(int $id, string $hash): ?CatalogImage
    {
        $image = $this->images->find($id);
        if ($image === null || !hash_equals(substr($image->getSha256(), 0, 16), $hash) || !$image->getItem()->isActive()) {
            return null;
        }
        foreach ($this->products->findBy(['catalogItem' => $image->getItem(), 'active' => true]) as $product) {
            foreach ($this->listings->findBy(['product' => $product, 'published' => true]) as $listing) {
                if ($listing->getChannel()->isActive()) {
                    return $image;
                }
            }
        }

        return null;
    }

    /** @return array{0: StorefrontCart, 1: string} */
    public function openCart(SalesChannel $channel): array
    {
        [$cart, $token] = StorefrontCart::open($channel);
        $this->entityManager->persist($cart);
        $this->entityManager->flush();

        return [$cart, $token];
    }

    public function cart(SalesChannel $channel, string $token): StorefrontCart
    {
        $cart = $this->carts->findOneBy(['tokenHash' => StorefrontCart::hashOf($token)]);
        if ($cart === null || $cart->getChannel() !== $channel || $cart->isExpired(new \DateTimeImmutable())) {
            throw EcommerceRefused::notFound('Cart not found or expired.');
        }

        return $cart;
    }

    /**
     * Replaces the cart contents: lines [{sku, quantity}], promotion_code, country, shipping_method.
     *
     * @param array<string, mixed> $input
     */
    public function fill(StorefrontCart $cart, array $input): StorefrontCart
    {
        $raw = $input['lines'] ?? [];
        if (!is_array($raw)) {
            throw EcommerceRefused::invalid('lines is a list of {sku, quantity}.');
        }
        $lines = [];
        foreach (array_values($raw) as $index => $line) {
            $sku = is_array($line) && is_string($line['sku'] ?? null) ? trim($line['sku']) : '';
            $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;
            $listing = $this->listingFor($cart->getChannel(), $sku);
            if ($listing === null) {
                throw EcommerceRefused::invalid(sprintf('Line %d: %s is not sold here.', $index + 1, $sku === '' ? 'this product' : $sku));
            }
            if (!is_int($quantity) || $quantity < 1 || $quantity > 999) {
                throw EcommerceRefused::invalid(sprintf('Line %d: the quantity is a whole number from 1 to 999.', $index + 1));
            }
            $productId = (int) $listing->getProduct()->getId();
            if (isset($lines[$productId])) {
                throw EcommerceRefused::invalid(sprintf('Line %d repeats %s.', $index + 1, $sku));
            }
            $lines[$productId] = ['product_id' => $productId, 'quantity' => $quantity];
        }
        $method = is_string($input['shipping_method'] ?? null) && $input['shipping_method'] !== '' ? $input['shipping_method'] : null;
        EcommerceRefused::guard(fn (): StorefrontCart => $cart->fill(array_values($lines), is_string($input['promotion_code'] ?? null) ? $input['promotion_code'] : null, is_string($input['country'] ?? null) ? $input['country'] : null, $method));
        $this->entityManager->flush();

        return $cart;
    }

    /**
     * The cart priced now. Lines whose product is no longer sold are reported, not priced.
     *
     * @return array<string, mixed>
     */
    public function price(StorefrontCart $cart): array
    {
        $channel = $cart->getChannel();
        $now = new \DateTimeImmutable();
        $lines = [];
        $unavailable = [];
        foreach ($cart->getLines() as $line) {
            $product = $this->products->find($line['product_id']);
            $listing = $product === null ? null : $this->listings->findOneBy(['channel' => $channel, 'product' => $product, 'published' => true]);
            if ($listing === null || !$product->isActive()) {
                $unavailable[] = $product?->getSku() ?? '#'.$line['product_id'];
                continue;
            }
            $lines[] = ['listing' => $listing, 'product' => $product, 'quantity' => $line['quantity'], 'unit_price_minor' => $listing->priceAt($now)];
        }
        $goods = array_sum(array_map(static fn (array $line): int => $line['quantity'] * $line['unit_price_minor'], $lines));
        $promotion = ['discount_minor' => 0, 'free_shipping' => false, 'code' => null, 'applied' => []];
        $problems = [];
        $giftCards = count(array_filter($lines, static fn (array $line): bool => $line['product']->isGiftCard()));
        $giftCardCart = $giftCards > 0 && $giftCards === count($lines);
        if ($giftCards > 0 && !$giftCardCart) {
            $problems[] = 'Gift cards are sold in an order of their own; check them out separately.';
        }
        if ($giftCardCart && $cart->getPromotionCode() !== null) {
            $problems[] = 'Promotion codes do not apply to gift cards.';
        }
        try {
            if (!$giftCardCart) {
                $promotion = $this->promotions->evaluate($channel, array_map(static fn (array $line): array => ['product_id' => (int) $line['product']->getId(), 'quantity' => $line['quantity'], 'unit_price_minor' => $line['unit_price_minor']], $lines), $cart->getPromotionCode(), null, $now);
            }
        } catch (EcommerceRefused $refused) {
            $problems[] = $refused->getMessage();
        }
        $quotes = $this->shipping->quotes($channel, $cart->getCountry(), array_map(static fn (array $line): array => ['product' => $line['product'], 'quantity' => $line['quantity']], $lines), $goods - $promotion['discount_minor']);
        $chosen = null;
        foreach ($quotes as $quote) {
            if ($quote['code'] === $cart->getShippingMethod() || ($cart->getShippingMethod() === null && $chosen === null)) {
                $chosen = $quote;
            }
        }
        if ($quotes === [] && $lines !== []) {
            $problems[] = $cart->getCountry() === null ? 'Give the shipping country to see the shipping methods.' : sprintf('No shipping method delivers this order to %s.', $cart->getCountry());
        }
        $shippingMinor = $promotion['free_shipping'] || $chosen === null ? 0 : $chosen['price_minor'];
        $taxNote = null;
        try {
            $treatment = $giftCardCart ? $this->tax->voucher() : $this->tax->decide($cart->getCountry(), null, null, $channel->getCurrency(), $goods);
        } catch (EcommerceRefused $refused) {
            $treatment = ['treatment' => 'untaxed', 'code' => null, 'rate_bp' => 0, 'rounding' => null, 'note' => ''];
            $taxNote = $refused->getMessage();
        }
        $totals = $this->totals->calculate(array_map(static fn (array $line): int => $line['quantity'] * $line['unit_price_minor'], $lines), $promotion['discount_minor'], $shippingMinor, $channel->pricesIncludeTax(), $treatment);
        $format = $this->money->formatMinor(...);

        return [
            'currency' => $channel->getCurrency(), 'prices_include_tax' => $channel->pricesIncludeTax(), 'country' => $cart->getCountry(), 'expires_at' => $cart->getExpiresAt()->format(\DateTimeInterface::ATOM),
            'checked_out' => $cart->getOrder() !== null,
            'lines' => array_map(fn (array $line, int $index): array => [
                'sku' => $line['product']->getSku(), 'name' => $line['product']->getName(), 'quantity' => $line['quantity'], 'unit_price' => $format($line['unit_price_minor']),
                'discount' => $format($totals['lines'][$index]['discount_minor']), 'total' => $format($totals['lines'][$index]['charged_minor'] - $totals['lines'][$index]['discount_minor']),
                'available' => min(self::AVAILABILITY_CAP, $this->events->sellable($line['listing'])),
            ], $lines, array_keys($lines)),
            'unavailable' => $unavailable,
            'promotion_code' => $promotion['code'], 'promotions' => array_map(static fn (array $applied): string => $applied['promotion']->getName(), $promotion['applied']),
            'shipping_methods' => array_map(static fn (array $quote): array => ['code' => $quote['code'], 'name' => $quote['name'], 'price' => $format($quote['price_minor'])], $quotes),
            'shipping_method' => $chosen['code'] ?? null,
            'payment_methods' => $this->payments->methods(),
            'gift_cards_accepted' => $this->payments->acceptsGiftCards() && !$giftCardCart,
            'discount' => $format($totals['discount_minor']), 'shipping' => $format($totals['shipping']['gross_minor']),
            'net' => $format($totals['net_minor']), 'tax' => $format($totals['tax_minor']), 'total' => $format($totals['gross_minor']),
            'tax_note' => $taxNote ?? ($giftCardCart ? $treatment['note'] : ($cart->getCountry() === null ? 'Tax is final once the shipping country is known.' : null)),
            'problems' => $problems,
        ];
    }

    /**
     * Turns the cart into an order with payment pending. The customer must accept the terms; the shipping address
     * decides tax; prices, discounts and shipping are worked out again here, never taken from the request.
     *
     * @param array<string, mixed> $input customer {name, email, phone, marketing_consent}, shipping_address, billing_address, accept_terms
     */
    public function checkout(StorefrontCart $cart, array $input): OnlineOrder
    {
        if ($cart->getOrder() !== null) {
            return $cart->getOrder();
        }
        $methods = $this->payments->methods();
        $giftCard = is_string($input['gift_card_code'] ?? null) && trim($input['gift_card_code']) !== '' ? $input['gift_card_code'] : null;
        if ($giftCard !== null && !$this->payments->acceptsGiftCards()) {
            throw EcommerceRefused::invalid('Gift cards are not accepted.');
        }
        // With a gift card the method may be left out; it is needed only if the card does not cover the order.
        if ($methods !== [] && !in_array($input['payment_method'] ?? null, $methods, true) && ($giftCard === null || ($input['payment_method'] ?? null) !== null)) {
            throw EcommerceRefused::invalid('Choose the payment method: '.implode(', ', $methods).'.');
        }
        if ($giftCard !== null) {
            // Checked before the order exists; spending it afterwards checks again under the card's lock.
            $card = $this->payments->findGiftCard($giftCard) ?? throw EcommerceRefused::invalid('This gift card code is not valid.');
            $refusal = $card->refusal(new \DateTimeImmutable()) ?? ($card->getCurrency() !== $cart->getChannel()->getCurrency() ? sprintf('This gift card is in %s.', $card->getCurrency()) : null);
            if ($refusal !== null) {
                throw EcommerceRefused::invalid($refusal);
            }
        }
        if (($input['accept_terms'] ?? false) !== true) {
            throw EcommerceRefused::invalid('The customer must accept the terms and conditions (accept_terms: true).');
        }
        if ($cart->getLines() === []) {
            throw EcommerceRefused::invalid('The cart is empty.');
        }
        if (!is_array($input['shipping_address'] ?? null)) {
            throw EcommerceRefused::invalid('Give the shipping address (name, line1, postal_code, city, country).');
        }
        $country = is_string($input['shipping_address']['country'] ?? null) ? strtoupper(trim($input['shipping_address']['country'])) : null;
        $cart->fill($cart->getLines(), $cart->getPromotionCode(), $country, $cart->getShippingMethod());
        $priced = $this->price($cart);
        if ($priced['unavailable'] !== []) {
            throw new EcommerceRefused('Some products are no longer sold: '.implode(', ', $priced['unavailable']).'. Update the cart.');
        }
        if ($priced['problems'] !== []) {
            throw new EcommerceRefused(implode(' ', $priced['problems']));
        }
        $customer = is_array($input['customer'] ?? null) ? $input['customer'] : [];
        $order = $this->orders->import($cart->getChannel(), [
            'external_order_id' => sprintf('WEB-%06d', $cart->getId()),
            'placed_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'customer' => array_intersect_key($customer, array_flip(['name', 'email', 'phone', 'marketing_consent'])),
            'shipping_address' => $input['shipping_address'],
            'billing_address' => is_array($input['billing_address'] ?? null) ? $input['billing_address'] : null,
            'lines' => array_map(static fn (array $line): array => ['product_id' => $line['product_id'], 'quantity' => $line['quantity']], $cart->getLines()),
            'shipping' => ['amount' => $priced['shipping']],
            'promotion_code' => $cart->getPromotionCode(),
            'shipping_method' => $priced['shipping_method'],
        ], 'storefront:'.$cart->getChannel()->getCode(), 'checkout')['order'];
        $cart = $this->carts->find($cart->getId()) ?? $cart;
        $cart->checkedOut($order);
        $this->entityManager->flush();
        if ($giftCard !== null) {
            $this->payments->redeemGiftCard($order, $giftCard, 'storefront:'.$cart->getChannel()->getCode());
        }

        return $order;
    }

    /**
     * Spends a gift card on the cart's order after checkout (for a second card, or when the shopper adds one later).
     *
     * @return array<string, mixed>
     */
    public function redeem(StorefrontCart $cart, mixed $code): array
    {
        $order = $cart->getOrder() ?? throw new EcommerceRefused('Check the cart out first.');
        $result = $this->payments->redeemGiftCard($order, $code, 'storefront:'.$cart->getChannel()->getCode());

        return ['paid' => $this->money->formatMinor($result['amount_minor']), 'due' => $this->money->formatMinor($result['due_minor']), 'card_balance' => $this->money->formatMinor($result['balance_minor']), 'currency' => $order->getCurrency(), 'payment_status' => $order->getPaymentStatus()];
    }

    /**
     * Starts paying what is left on the cart's order (after a gift card, or again after a failed card payment).
     *
     * @return array<string, mixed>
     */
    public function pay(StorefrontCart $cart, mixed $method): array
    {
        $order = $cart->getOrder() ?? throw new EcommerceRefused('Check the cart out first.');

        return $this->payment($order, $method) ?? throw new EcommerceRefused('This order needs no payment now.');
    }

    /** @return array{balance: string, currency: string, expires_on: ?string, usable: bool} */
    public function giftCardBalance(mixed $code): array
    {
        $card = is_string($code) ? $this->payments->findGiftCard($code) : null;
        if ($card === null || !$this->payments->acceptsGiftCards()) {
            throw EcommerceRefused::notFound('This gift card code is not valid.');
        }

        return ['balance' => $this->money->formatMinor($card->getBalanceMinor()), 'currency' => $card->getCurrency(), 'expires_on' => $card->getExpiresOn()?->format('Y-m-d'), 'usable' => $card->refusal(new \DateTimeImmutable()) === null];
    }

    private function listingFor(SalesChannel $channel, string $sku): ?ChannelListing
    {
        $product = $sku === '' ? null : $this->products->findOneBy(['sku' => $sku]);
        if ($product === null || !$product->isActive()) {
            return null;
        }

        return $this->listings->findOneBy(['channel' => $channel, 'product' => $product, 'published' => true]);
    }

    /** @return array<string, mixed> */
    private function variant(ChannelListing $listing, \DateTimeImmutable $now): array
    {
        $product = $listing->getProduct();
        $available = $this->events->sellable($listing);

        return [
            'sku' => $product->getSku(), 'name' => $product->getName(), 'attributes' => (object) $product->getAttributes(), 'kind' => $product->getKind(), 'barcode' => $product->getBarcode(),
            'price' => $this->money->formatMinor($listing->priceAt($now)), 'regular_price' => $this->money->formatMinor($listing->getPriceMinor()), 'on_sale' => $listing->isOnSaleAt($now),
            'sale_until' => $listing->isOnSaleAt($now) ? $listing->getSaleUntil()?->format(\DateTimeInterface::ATOM) : null,
            'currency' => $listing->getChannel()->getCurrency(), 'prices_include_tax' => $listing->getChannel()->pricesIncludeTax(),
            'in_stock' => $available > 0, 'available' => min(self::AVAILABILITY_CAP, $available), 'backorders' => $listing->getChannel()->allowsBackorders(),
            'weight_grams' => $product->getWeightGrams(),
        ];
    }

    /** @return array{url: string, alt: string} */
    private function image(CatalogImage $image): array
    {
        return ['url' => sprintf('/api/storefront/images/%d/%s', $image->getId(), substr($image->getSha256(), 0, 16)), 'alt' => $image->getAltText()];
    }
}
