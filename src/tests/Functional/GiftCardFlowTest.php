<?php

namespace App\Tests\Functional;

use App\Entity\OutboxMessage;
use App\Entity\User;
use App\Service\Payments\GiftCards;
use App\Tests\Support\RecordedHttp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, gift cards: sold in an order of their own without VAT and booked as a liability by the invoice, issued on
 * payment with the code sent through the signed webhook only, spent as order payments (partly, several cards, under
 * the card lock), refunded back to the card, cancelled before their money is refunded, sold by hand, expired with
 * breakage, and the liability reconciled with the ledger at every step.
 */
final class GiftCardFlowTest extends ApiTestCase
{
    private int $channel;
    private int $mug;
    private int $gift;

    protected function setUp(): void
    {
        parent::setUp();
        RecordedHttp::reset();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        foreach (['cs' => ['ROLE_CUSTOMER_SERVICE'], 'shop' => ['ROLE_ECOMMERCE_MANAGER'], 'finance2' => ['ROLE_FINANCE', 'ROLE_CUSTOMER_SERVICE']] as $name => $roles) {
            $user = (new User())->setEmail($name.'@example.test')->setPasswordHash('x')->setRoles($roles);
            $entityManager->persist($user);
            $this->users[$name] = $user;
        }
        $entityManager->flush();
        foreach (['ecommerce', 'payments'] as $module) {
            $this->call('admin', 'PUT', '/api/settings/modules/'.$module, ['enabled' => true]);
        }
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['auto_invoice' => 1]]);
        $this->call('admin', 'PUT', '/api/settings/modules/payments', ['settings' => ['refund_limit' => 10]]);
        $this->openLedger(['accounts_receivable' => ['1200', 'asset'], 'revenue' => ['4000', 'revenue'], 'cash' => ['1000', 'asset'], 'payment_clearing' => ['1050', 'asset'], 'payment_fees' => ['6100', 'expense'], 'gift_card_liability' => ['2400', 'liability']]);
        $client = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'];
        $warehouse = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        $this->mug = $this->call('finance', 'POST', '/api/products', ['sku' => 'MUG', 'name' => 'Mug', 'currency' => 'EUR', 'unit_price' => '10.00'], 201)['id'];
        $this->gift = $this->call('finance', 'POST', '/api/products', ['sku' => 'GIFT50', 'name' => 'Gift card 50', 'currency' => 'EUR', 'unit_price' => '50.00'], 201)['id'];
        $this->call('shop', 'PUT', "/api/ecommerce/catalog/products/{$this->gift}", ['kind' => 'gift_card']);
        $this->channel = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $client, 'warehouse_id' => $warehouse, 'allow_backorders' => true], 201)['id'];
        $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/listings/{$this->mug}", ['price' => '40.00', 'published' => true]);
        $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/listings/{$this->gift}", ['price' => '50.00', 'published' => true]);
        $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/endpoints", ['url' => 'https://shop.example.com/hook', 'events' => ['gift_card.issued']], 201);
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    /** @param list<array{sku: string, quantity: int}> $lines */
    private function order(string $id, array $lines, int $expected = 201): array
    {
        return $this->call('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", ['external_order_id' => $id, 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'S 1', 'lines' => $lines], $expected);
    }

    /** @return list<string> the codes the channel was sent, oldest first */
    private function issuedCodes(): array
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $messages = $entityManager->getRepository(OutboxMessage::class)->findBy(['event' => 'gift_card.issued'], ['id' => 'ASC']);

        return array_map(static fn (OutboxMessage $message): string => $message->getPayload()['data']['code'], $messages);
    }

    private function liability(): array
    {
        return $this->call('finance', 'GET', '/api/payments/gift-cards/liability?currency=EUR');
    }

    public function test_gift_cards_are_sold_spent_refunded_cancelled_and_reconciled(): void
    {
        self::assertSame(409, $this->callAs('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", json_encode(['external_order_id' => 'G-0', 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'S 1', 'lines' => [['sku' => 'GIFT50', 'quantity' => 1]]])), 'gift cards are off');
        $this->call('admin', 'PUT', '/api/settings/modules/payments', ['settings' => ['gift_cards' => true]]);
        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", json_encode(['external_order_id' => 'G-0', 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'S 1', 'lines' => [['sku' => 'GIFT50', 'quantity' => 1], ['sku' => 'MUG', 'quantity' => 1]]])), 'gift cards are sold on their own');
        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", json_encode(['external_order_id' => 'G-0', 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'S 1', 'lines' => [['sku' => 'GIFT50', 'quantity' => 1]], 'shipping' => ['amount' => '4.90']])), 'no shipping charge');

        // Selling two cards: no VAT, no stock; the cards appear when the order is paid.
        $sale = $this->order('G-1', [['sku' => 'GIFT50', 'quantity' => 2]]);
        self::assertSame([], $this->call('cs', 'GET', '/api/payments/gift-cards?order_id='.$sale['id']), 'nothing issued before payment');
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$sale['id'].'/payment', ['reference' => 'CASH-1']);
        $cards = $this->call('cs', 'GET', '/api/payments/gift-cards?order_id='.$sale['id']);
        self::assertSame([['50.00', '50.00', 'active', 'order'], ['50.00', '50.00', 'active', 'order']], array_map(static fn (array $card): array => [$card['value'], $card['balance'], $card['status'], $card['origin']], $cards));
        self::assertArrayNotHasKey('code', $cards[0], 'codes are never listed');
        $codes = $this->issuedCodes();
        self::assertCount(2, $codes);
        self::assertMatchesRegularExpression('/^[2-9A-Z]{4}(-[2-9A-Z]{4}){3}$/', $codes[0]);
        self::assertSame(substr(str_replace('-', '', $codes[1]), -4), $cards[0]['last4'], 'newest card first');
        $saleView = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$sale['id']);
        self::assertSame(['voucher', '0.00', 'draft'], [$saleView['totals']['treatment'], $saleView['totals']['tax'], $saleView['invoice']['status']], $this->lastBody);
        $saleInvoice = $saleView['invoice']['id'];
        self::assertSame([], $this->call('shop', 'GET', '/api/ecommerce/reports/sales?from=2026-11-01&to=2026-11-30&currency=EUR')['by_product'], 'gift cards are not sales');
        self::assertSame(['0.00', '100.00'], [$this->liability()['ledger'], $this->liability()['sold_not_invoiced']], 'booked once the invoice is issued');
        $this->call('finance', 'POST', "/api/invoices/$saleInvoice/issue");
        self::assertSame('paid', $this->call('finance', 'GET', "/api/invoices/$saleInvoice")['status']);
        self::assertSame(['100.00', '100.00', '0.00'], [$this->liability()['outstanding'], $this->liability()['ledger'], $this->liability()['difference']]);

        // Spending them: the first card covers 50.00 of 80.00, the second the rest; codes are found in any spelling.
        $mugs = $this->order('M-1', [['sku' => 'MUG', 'quantity' => 2]]);
        self::assertInvalid($this->callAs('cs', 'POST', '/api/payments/orders/'.$mugs['id'].'/gift-card', '{"code":"2222-3333-4444-5555"}'), 'unknown code');
        $first = $this->call('cs', 'POST', '/api/payments/orders/'.$mugs['id'].'/gift-card', ['code' => strtolower(str_replace('-', ' ', $codes[0]))], 201);
        self::assertSame(['50.00', '30.00', '0.00', 'pending'], [$first['paid'], $first['due'], $first['card_balance'], $first['payment_status']]);
        self::assertInvalid($this->callAs('cs', 'POST', '/api/payments/orders/'.$mugs['id'].'/gift-card', json_encode(['code' => $codes[0]])), 'the card is empty');
        $second = $this->call('cs', 'POST', '/api/payments/orders/'.$mugs['id'].'/gift-card', ['code' => $codes[1]], 201);
        self::assertSame(['30.00', '0.00', '20.00', 'paid'], [$second['paid'], $second['due'], $second['card_balance'], $second['payment_status']]);
        $giftOrder = $this->order('G-2', [['sku' => 'GIFT50', 'quantity' => 1]]);
        self::assertInvalid($this->callAs('cs', 'POST', '/api/payments/orders/'.$giftOrder['id'].'/gift-card', json_encode(['code' => $codes[1]])), 'gift cards do not buy gift cards');
        self::assertSame(['20.00', '80.00', '100.00', '0.00'], [$this->liability()['outstanding'], $this->liability()['spent_not_settled'], $this->liability()['ledger'], $this->liability()['difference']]);
        $mugInvoice = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$mugs['id'])['invoice']['id'];
        $this->call('finance', 'POST', "/api/invoices/$mugInvoice/issue");
        self::assertSame('paid', $this->call('finance', 'GET', "/api/invoices/$mugInvoice")['status'], 'settled from the gift card liability');
        self::assertSame(['20.00', '20.00', '0.00'], [$this->liability()['outstanding'], $this->liability()['ledger'], $this->liability()['difference']]);

        // A refund of the second card's payment goes back onto the card, without finance approval.
        $payments = $this->call('cs', 'GET', '/api/payments/orders/'.$mugs['id'])['payments'];
        self::assertSame(['gift_card', 'gift_card'], array_column($payments, 'provider'));
        $refunded = $this->call('cs', 'POST', '/api/payments/'.$payments[1]['id'].'/refunds', ['amount' => '30.00', 'reason' => 'Mug broken'], 201);
        self::assertSame('completed', $refunded['payments'][1]['refunds'][0]['status']);
        $card = $this->call('cs', 'GET', '/api/payments/gift-cards/'.$cards[0]['id']);
        self::assertSame(['50.00', ['issue', 'redeem', 'refund']], [$card['balance'], array_column($card['transactions'], 'type')]);
        $this->call('finance', 'POST', "/api/invoices/$mugInvoice/credit-notes", ['reason' => 'Mug broken', 'items' => [['description' => 'Mug', 'amount' => '30.00']]], 201);
        self::assertSame(['50.00', '0.00'], [$this->liability()['outstanding'], $this->liability()['difference']]);

        // Taking back an unused card: its order's payment is refunded only after finance cancels the card.
        $salePayment = $this->call('cs', 'GET', '/api/payments/orders/'.$sale['id'])['payments'][0]['id'];
        self::assertSame(409, $this->callAs('finance2', 'POST', "/api/payments/$salePayment/refunds", '{"amount":"50.00","reason":"Withdrawal"}'), 'the customer would keep both');
        self::assertSame(403, $this->callAs('cs', 'POST', '/api/payments/gift-cards/'.$cards[0]['id'].'/void', '{"reason":"Withdrawal"}'));
        self::assertSame('voided', $this->call('finance', 'POST', '/api/payments/gift-cards/'.$cards[0]['id'].'/void', ['reason' => 'Withdrawal'])['status']);
        self::assertInvalid($this->callAs('cs', 'POST', '/api/payments/orders/'.$giftOrder['id'].'/gift-card', json_encode(['code' => $codes[1]])));
        self::assertSame(409, $this->callAs('finance2', 'POST', "/api/payments/$salePayment/refunds", '{"amount":"60.00","reason":"Withdrawal"}'));
        $this->call('finance2', 'POST', "/api/payments/$salePayment/refunds", ['amount' => '50.00', 'reason' => 'Withdrawal'], 201);
        self::assertSame('50.00', $this->liability()['cancelled_not_credited']);
        $this->call('finance', 'POST', "/api/invoices/$saleInvoice/credit-notes", ['reason' => 'Withdrawal', 'items' => [['description' => 'Gift card', 'amount' => '50.00']]], 201);
        self::assertSame(['0.00', '0.00', '0.00'], [$this->liability()['outstanding'], $this->liability()['ledger'], $this->liability()['difference']]);

        // A card sold by hand (cash), which expires: the rest becomes revenue (breakage).
        self::assertSame(403, $this->callAs('cs', 'POST', '/api/payments/gift-cards', '{"value":"25.00","currency":"EUR"}'));
        $manual = $this->call('finance', 'POST', '/api/payments/gift-cards', ['value' => '25.00', 'currency' => 'EUR', 'reference' => 'Counter sale', 'expires_on' => (new \DateTimeImmutable('today'))->format('Y-m-d')], 201);
        self::assertSame(['manual', '25.00'], [$manual['origin'], $manual['balance']]);
        self::assertSame($manual['id'], $this->call('cs', 'POST', '/api/payments/gift-cards/lookup', ['code' => $manual['code']])['id']);
        self::assertSame(['25.00', '25.00', '0.00'], [$this->liability()['outstanding'], $this->liability()['ledger'], $this->liability()['difference']]);
        self::assertSame(0, static::getContainer()->get(GiftCards::class)->expire(new \DateTimeImmutable('today')), 'valid through its last day');
        self::assertSame(1, static::getContainer()->get(GiftCards::class)->expire(new \DateTimeImmutable('+1 day')));
        self::assertSame(['expired', '0.00'], [$this->call('cs', 'GET', '/api/payments/gift-cards/'.$manual['id'])['status'], $this->json()['balance']]);
        self::assertSame(['0.00', '0.00', '0.00'], [$this->liability()['outstanding'], $this->liability()['ledger'], $this->liability()['difference']]);

        $reconciliation = $this->call('finance', 'GET', '/api/finance/reports/subledger-reconciliation?currency=EUR');
        self::assertSame([[], [], []], [$reconciliation['missing_postings'], $reconciliation['amount_mismatches'], $reconciliation['orphaned_postings']], $this->lastBody);
        self::assertSame('0.00', $reconciliation['receivables']['difference']);
    }

    public function test_storefront_checkout_with_gift_card_blocking_and_cancellation(): void
    {
        $this->call('admin', 'PUT', '/api/settings/modules/payments', ['settings' => ['gift_cards' => true]]);
        $card = $this->call('finance', 'POST', '/api/payments/gift-cards', ['value' => '25.00', 'currency' => 'EUR'], 201);
        $key = $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/api-keys", ['label' => 'Shop'], 201)['key'];
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $key];
        $shop = function (string $method, string $uri, array $body = []) use ($headers): array {
            static::ensureKernelShutdown();
            $this->client = static::createClient();
            $this->client->request($method, $uri, server: $headers, content: json_encode((object) $body));

            return [$this->client->getResponse()->getStatusCode(), json_decode((string) $this->client->getResponse()->getContent(), true)];
        };

        // A cart of gift cards is priced without VAT or shipping; mixing them with goods is not allowed.
        [, $cart] = $shop('POST', '/api/storefront/carts');
        $token = $cart['token'];
        [, $priced] = $shop('PUT', "/api/storefront/carts/$token", ['lines' => [['sku' => 'GIFT50', 'quantity' => 1]], 'country' => 'LV']);
        self::assertSame(['0.00', '50.00', '0.00', false], [$priced['tax'], $priced['total'], $priced['shipping'], $priced['gift_cards_accepted']]);
        [, $priced] = $shop('PUT', "/api/storefront/carts/$token", ['lines' => [['sku' => 'GIFT50', 'quantity' => 1], ['sku' => 'MUG', 'quantity' => 1]], 'country' => 'LV']);
        self::assertStringContainsString('order of their own', implode(' ', $priced['problems']));

        // The balance check, then checkout of a 40.00 mug with the 25.00 card and a bank transfer for the rest.
        self::assertSame(404, $shop('POST', '/api/storefront/gift-cards/balance', ['code' => '2222-3333-4444-5555'])[0]);
        self::assertSame(['25.00', true], array_values(array_intersect_key($shop('POST', '/api/storefront/gift-cards/balance', ['code' => $card['code']])[1], array_flip(['balance', 'usable']))));
        [, $cart] = $shop('POST', '/api/storefront/carts');
        $token = $cart['token'];
        $shop('PUT', "/api/storefront/carts/$token", ['lines' => [['sku' => 'MUG', 'quantity' => 1]]]);
        $checkout = ['customer' => ['name' => 'Bo', 'email' => 'bo@example.test'], 'shipping_address' => ['name' => 'Bo', 'line1' => 'S 2', 'postal_code' => '2', 'city' => 'T', 'country' => 'LV'], 'accept_terms' => true];
        self::assertSame(400, $shop('POST', "/api/storefront/carts/$token/checkout", $checkout + ['gift_card_code' => '2222-3333-4444-5555'])[0], 'an unknown card stops checkout before the order exists');
        [$status, $placed] = $shop('POST', "/api/storefront/carts/$token/checkout", $checkout + ['gift_card_code' => $card['code'], 'payment_method' => 'bank_transfer']);
        self::assertSame([201, 'pending', '15.00'], [$status, $placed['payment_status'], $placed['due']], json_encode($placed));
        self::assertStringContainsString('Transfer 15.00 EUR', $placed['payment']['instructions']);
        self::assertSame('0.00', $shop('POST', '/api/storefront/gift-cards/balance', ['code' => $card['code']])[1]['balance']);

        // Cancelling the order puts the money back on the card at once.
        $orderId = $this->call('cs', 'GET', '/api/ecommerce/orders')[0]['id'];
        $this->call('cs', 'POST', "/api/ecommerce/orders/$orderId/cancel", ['reason' => 'Changed my mind']);
        self::assertSame('25.00', $this->call('cs', 'GET', '/api/payments/gift-cards/'.$card['id'])['balance']);

        // A blocked card cannot be spent; a new code replaces a lost one.
        $this->call('cs', 'POST', '/api/payments/gift-cards/'.$card['id'].'/block', ['blocked' => true]);
        $mugs = $this->order('M-9', [['sku' => 'MUG', 'quantity' => 1]]);
        self::assertInvalid($this->callAs('cs', 'POST', "/api/payments/orders/{$mugs['id']}/gift-card", json_encode(['code' => $card['code']])));
        self::assertStringContainsString('blocked', $this->lastBody);
        $this->call('cs', 'POST', '/api/payments/gift-cards/'.$card['id'].'/block', ['blocked' => false]);
        $replaced = $this->call('cs', 'POST', '/api/payments/gift-cards/'.$card['id'].'/new-code');
        self::assertInvalid($this->callAs('cs', 'POST', "/api/payments/orders/{$mugs['id']}/gift-card", json_encode(['code' => $card['code']])), 'the old code stopped working');
        self::assertSame('15.00', $this->call('cs', 'POST', "/api/payments/orders/{$mugs['id']}/gift-card", ['code' => $replaced['code']], 201)['due']);

        // A gift card order whose card was spent cannot be cancelled.
        $sale = $this->order('G-5', [['sku' => 'GIFT50', 'quantity' => 1]]);
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$sale['id'].'/payment', ['reference' => 'CASH-5']);
        $code = $this->issuedCodes()[0];
        $this->call('cs', 'POST', "/api/payments/orders/{$mugs['id']}/gift-card", ['code' => $code], 201);
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/ecommerce/orders/'.$sale['id'].'/cancel', '{"reason":"No"}'));
        // An unused one can: its card is cancelled and the payment refund requested.
        $unused = $this->order('G-6', [['sku' => 'GIFT50', 'quantity' => 1]]);
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$unused['id'].'/payment', ['reference' => 'CASH-6']);
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$unused['id'].'/cancel', ['reason' => 'Withdrawal']);
        self::assertSame('voided', $this->call('cs', 'GET', '/api/payments/gift-cards?order_id='.$unused['id'])[0]['status']);
        self::assertSame('pending_approval', $this->call('cs', 'GET', '/api/payments/orders/'.$unused['id'])['payments'][0]['refunds'][0]['status'], 'money above the limit waits for finance');
    }
}
