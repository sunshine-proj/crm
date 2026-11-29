<?php

namespace App\Tests\Functional;

use App\Entity\BankAccount;
use App\Entity\BankStatementImport;
use App\Entity\BankStatementLine;
use App\Entity\User;
use App\Tests\Support\RecordedHttp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, payments (against recorded Stripe responses only): payment intents created on the server, signed webhooks
 * processed once by event id, settlement of the issued invoice through the clearing account, refunds with finance
 * approval above the limit, chargebacks, payouts split and matched to the bank statement, and manual methods.
 */
final class PaymentFlowTest extends ApiTestCase
{
    private const WEBHOOK_SECRET = 'whsec_testsecret0123456789';
    private int $channel;
    private int $mug;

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
            self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/'.$module, '{"enabled":true}'), $this->lastBody);
        }
        $this->openLedger(['accounts_receivable' => ['1200', 'asset'], 'revenue' => ['4000', 'revenue'], 'cash' => ['1000', 'asset'], 'payment_clearing' => ['1050', 'asset'], 'payment_fees' => ['6100', 'expense']]);
        $client = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'];
        $warehouse = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        $this->mug = $this->call('finance', 'POST', '/api/products', ['sku' => 'MUG', 'name' => 'Mug', 'currency' => 'EUR', 'unit_price' => '10.00'], 201)['id'];
        $this->channel = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $client, 'warehouse_id' => $warehouse, 'allow_backorders' => true], 201)['id'];
        $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/listings/{$this->mug}", ['price' => '40.00', 'published' => true]);
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    private function configureStripe(): void
    {
        $this->call('admin', 'PUT', '/api/payments/config/stripe', ['publishable_key' => 'pk_test_abcdefgh123', 'secret_key' => 'sk_test_abcdefgh456', 'webhook_secret' => self::WEBHOOK_SECRET]);
    }

    private function order(string $id, int $quantity = 2): array
    {
        return $this->call('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", ['external_order_id' => $id, 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'S 1', 'lines' => [['sku' => 'MUG', 'quantity' => $quantity]]], 201);
    }

    /** @param array<string, mixed> $object */
    private function webhook(string $eventId, string $type, array $object, ?string $secret = self::WEBHOOK_SECRET): int
    {
        $payload = json_encode(['id' => $eventId, 'type' => $type, 'data' => ['object' => $object]]);
        $time = time();
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($secret !== null) {
            $headers['HTTP_STRIPE_SIGNATURE'] = sprintf('t=%d,v1=%s', $time, hash_hmac('sha256', $time.'.'.$payload, $secret));
        }
        $this->client->request('POST', '/api/connectors/payments/stripe', server: $headers, content: $payload);
        $this->lastBody = (string) $this->client->getResponse()->getContent();

        return $this->client->getResponse()->getStatusCode();
    }

    public function test_card_payment_settlement_refunds_chargebacks_and_payouts(): void
    {
        self::assertInvalid($this->callAs('admin', 'PUT', '/api/payments/config/stripe', json_encode(['publishable_key' => 'pk_live_abcdefgh123', 'secret_key' => 'sk_test_abcdefgh456', 'webhook_secret' => self::WEBHOOK_SECRET])), 'test and live keys do not mix');
        self::assertSame(403, $this->callAs('finance', 'PUT', '/api/payments/config/stripe', '{}'));
        $this->configureStripe();
        $config = $this->call('finance', 'GET', '/api/payments/config');
        self::assertSame(['h456', 'card'], [$config['stripe']['secret_key_hint'], $config['methods'][0]]);
        self::assertStringNotContainsString('sk_test_abcdefgh456', $this->lastBody);
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['auto_invoice' => 1]]);
        $this->call('admin', 'PUT', '/api/settings/modules/payments', ['settings' => ['refund_limit' => 10]]);

        $order = $this->order('C-1');
        RecordedHttp::respond(200, ['id' => 'pi_1', 'client_secret' => 'pi_1_secret_abc', 'status' => 'requires_payment_method']);
        $started = $this->call('cs', 'POST', '/api/payments/orders/'.$order['id'].'/start', ['method' => 'card'], 201);
        self::assertSame(['pi_1_secret_abc', 'pk_test_abcdefgh123'], [$started['client_secret'], $started['publishable_key']]);
        $sent = RecordedHttp::$sent[0];
        self::assertSame(['POST', 'https://api.stripe.com/v1/payment_intents'], [$sent['method'], $sent['url']]);
        self::assertStringContainsString('amount=8000', $sent['options']['body']);
        self::assertStringContainsString('capture_method=automatic', $sent['options']['body']);
        $headers = implode("\n", $sent['options']['headers']);
        self::assertStringContainsString('Authorization: Bearer sk_test_abcdefgh456', $headers);
        self::assertStringContainsString('Idempotency-Key: order-', $headers);

        // The webhook: signature first, then each event once.
        self::assertSame(401, $this->webhook('evt_1', 'payment_intent.succeeded', ['id' => 'pi_1', 'amount_received' => 8000], null));
        self::assertSame(401, $this->webhook('evt_1', 'payment_intent.succeeded', ['id' => 'pi_1', 'amount_received' => 8000], 'whsec_wrong00000000'));
        self::assertSame(200, $this->webhook('evt_1', 'payment_intent.succeeded', ['id' => 'pi_1', 'amount_received' => 8000, 'payment_method_types' => ['card']]), $this->lastBody);
        self::assertSame('processed', $this->json()['outcome']);
        self::assertSame(200, $this->webhook('evt_1', 'payment_intent.succeeded', ['id' => 'pi_1', 'amount_received' => 8000]));
        self::assertSame('duplicate', $this->json()['outcome'], 'a replay changes nothing');
        self::assertSame('ignored', ($this->webhook('evt_2', 'payment_intent.succeeded', ['id' => 'pi_unknown']) === 200 ? $this->json() : [])['outcome']);
        $paid = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
        self::assertSame(['paid', 'pi_1', 'draft'], [$paid['payment_status'], $paid['payment_reference'], $paid['invoice']['status']]);

        // Issuing the invoice settles it from the captured payment, through the clearing account.
        $this->call('finance', 'POST', '/api/invoices/'.$paid['invoice']['id'].'/issue');
        self::assertSame('paid', $this->call('finance', 'GET', '/api/invoices/'.$paid['invoice']['id'])['status']);
        $payments = $this->call('cs', 'GET', '/api/payments/orders/'.$order['id']);
        self::assertSame(['captured', '80.00', true, 'card'], [$payments['payments'][0]['status'], $payments['payments'][0]['captured'], $payments['payments'][0]['settled'], $payments['payments'][0]['method']]);
        $paymentId = $payments['payments'][0]['id'];

        // Refunds: above the limit they wait for a second finance user; within it they run at once.
        self::assertInvalid($this->callAs('cs', 'POST', "/api/payments/$paymentId/refunds", '{"amount":"90.00","reason":"Too much"}'));
        $waiting = $this->call('cs', 'POST', "/api/payments/$paymentId/refunds", ['amount' => '50.00', 'reason' => 'Damaged parcel'], 201)['payments'][0]['refunds'][0];
        self::assertSame('pending_approval', $waiting['status']);
        self::assertSame(403, $this->callAs('cs', 'POST', '/api/payments/refunds/'.$waiting['id'].'/approve'));
        self::assertSame(1, count($this->call('finance', 'GET', '/api/payments/refunds?status=pending_approval')));
        RecordedHttp::respond(200, ['id' => 're_1', 'status' => 'succeeded']);
        $approved = $this->call('finance', 'POST', '/api/payments/refunds/'.$waiting['id'].'/approve');
        self::assertSame(['completed', 're_1', 'finance@example.test'], [$approved['status'], $approved['reference'], $approved['decided_by']]);
        self::assertStringContainsString('payment_intent=pi_1', RecordedHttp::$sent[1]['options']['body']);
        RecordedHttp::respond(200, ['id' => 're_2', 'status' => 'succeeded']);
        self::assertSame('completed', $this->call('finance2', 'POST', "/api/payments/$paymentId/refunds", ['amount' => '20.00', 'reason' => 'Goodwill'], 201)['payments'][0]['refunds'][1]['status'], 'finance refunds directly');
        self::assertSame('70.00', $this->call('cs', 'GET', '/api/payments/orders/'.$order['id'])['payments'][0]['refunded']);
        self::assertSame(200, $this->webhook('evt_3', 'charge.refunded', ['payment_intent' => 'pi_1', 'amount_refunded' => 7000]));
        self::assertSame('ignored', $this->json()['outcome'], 'already recorded');
        // A refund made in the Stripe dashboard is recorded from its webhook.
        self::assertSame(200, $this->webhook('evt_4', 'charge.refunded', ['payment_intent' => 'pi_1', 'amount_refunded' => 7500]));
        self::assertSame('75.00', $this->call('cs', 'GET', '/api/payments/orders/'.$order['id'])['payments'][0]['refunded']);

        // A chargeback on the remaining 5.00, lost.
        self::assertSame(200, $this->webhook('evt_5', 'charge.dispute.created', ['id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount' => 500, 'reason' => 'fraudulent', 'status' => 'needs_response']));
        self::assertSame(['needs_response', 'fraudulent'], [$this->call('cs', 'GET', '/api/payments/disputes')[0]['status'], $this->json()[0]['reason']]);
        self::assertSame(200, $this->webhook('evt_6', 'charge.dispute.closed', ['id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount' => 500, 'status' => 'lost']));
        $after = $this->call('cs', 'GET', '/api/payments/orders/'.$order['id']);
        self::assertSame(['refunded', '80.00', 'lost'], [$after['payments'][0]['status'], $after['payments'][0]['refunded'], $after['disputes'][0]['status']]);

        // The payout: 80.00 charged less 2.30 fee, 75.00 refunded, 5.00 chargeback, 15.00 dispute fee.
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $account = new BankAccount('Main', null, 'EUR', null);
        $import = new BankStatementImport($account, 'statement.csv', 'csv', str_repeat('a', 64), null, null, null, null, 'finance@example.test');
        $entityManager->persist($account);
        $entityManager->persist($import);
        $entityManager->persist(new BankStatementLine($import, new \DateTimeImmutable('today'), -1730, 'EUR', 'STRIPE PAYOUT', 'Stripe', null, 'line-1'));
        $entityManager->flush();
        RecordedHttp::respond(200, ['data' => [
            ['id' => 'txn_1', 'type' => 'charge', 'amount' => 8000, 'fee' => 230, 'net' => 7770, 'source' => ['payment_intent' => 'pi_1']],
            ['id' => 'txn_2', 'type' => 'refund', 'amount' => -7500, 'fee' => 0, 'net' => -7500, 'source' => ['payment_intent' => 'pi_1']],
            ['id' => 'txn_3', 'type' => 'adjustment', 'reporting_category' => 'dispute', 'amount' => -500, 'fee' => 1500, 'net' => -2000, 'source' => ['payment_intent' => 'pi_1']],
        ], 'has_more' => false]);
        self::assertSame(200, $this->webhook('evt_7', 'payout.paid', ['id' => 'po_1', 'amount' => -1730, 'currency' => 'eur', 'arrival_date' => time()]), $this->lastBody);
        $payout = $this->call('finance', 'GET', '/api/payments/payouts')[0];
        self::assertSame(['-17.30', '17.30', '80.00', '-75.00', '-5.00', true], [$payout['amount'], $payout['fees'], $payout['charges'], $payout['refunds'], $payout['chargebacks'], $payout['matched']], 'matched to the bank line of the same amount');
        self::assertSame('17.30', $this->call('cs', 'GET', '/api/payments/orders/'.$order['id'])['payments'][0]['fee']);

        // The sub-ledgers still agree with the general ledger.
        $reconciliation = $this->call('finance', 'GET', '/api/finance/reports/subledger-reconciliation?currency=EUR');
        self::assertSame([[], [], []], [$reconciliation['missing_postings'], $reconciliation['amount_mismatches'], $reconciliation['orphaned_postings']], $this->lastBody);
        self::assertSame('0.00', $reconciliation['receivables']['difference']);
    }

    public function test_manual_methods_capture_on_shipment_and_storefront_checkout(): void
    {
        self::assertSame(['bank_transfer'], $this->call('cs', 'GET', '/api/payments/orders/'.$this->order('M-0')['id'])['methods'], 'no card before Stripe is set up');
        $this->call('admin', 'PUT', '/api/settings/modules/payments', ['settings' => ['cash_on_delivery' => true, 'capture_on_shipment' => true, 'refund_limit' => 10]]);
        $this->configureStripe();

        // Bank transfer: instructions, then customer service records the money.
        $transfer = $this->order('M-1');
        $instructions = $this->call('cs', 'POST', '/api/payments/orders/'.$transfer['id'].'/start', ['method' => 'bank_transfer'], 201);
        self::assertStringContainsString('80.00 EUR with reference SO-', $instructions['instructions']);
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$transfer['id'].'/payment', ['reference' => 'BANK-77']);
        $view = $this->call('cs', 'GET', '/api/payments/orders/'.$transfer['id']);
        self::assertSame(['bank_transfer', 'captured', '80.00'], [$view['payments'][0]['provider'], $view['payments'][0]['status'], $view['payments'][0]['captured']]);
        // Cancelling a paid order asks for the refund, which needs finance above the limit.
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$transfer['id'].'/cancel', ['reason' => 'Out of stock']);
        self::assertSame('pending_approval', $this->call('cs', 'GET', '/api/payments/orders/'.$transfer['id'])['payments'][0]['refunds'][0]['status']);

        // Card with capture on shipment: authorized first, captured when everything ships.
        $card = $this->order('M-2');
        RecordedHttp::respond(200, ['id' => 'pi_2', 'client_secret' => 'pi_2_secret', 'status' => 'requires_payment_method']);
        $this->call('cs', 'POST', '/api/payments/orders/'.$card['id'].'/start', ['method' => 'card'], 201);
        self::assertStringContainsString('capture_method=manual', RecordedHttp::$sent[0]['options']['body']);
        $this->webhook('evt_a', 'payment_intent.amount_capturable_updated', ['id' => 'pi_2']);
        self::assertSame(['authorized', 'pending'], [$this->call('cs', 'GET', '/api/payments/orders/'.$card['id'])['payments'][0]['status'], $this->call('cs', 'GET', '/api/ecommerce/orders/'.$card['id'])['payment_status']]);
        RecordedHttp::respond(200, ['id' => 'pi_2', 'status' => 'succeeded', 'amount_received' => 8000]);
        $this->call('user', 'POST', '/api/sales-orders/'.$card['sales_order_id'].'/shipments', ['items' => [['product_id' => $this->mug, 'quantity' => 2]]], 201);
        self::assertStringEndsWith('/v1/payment_intents/pi_2/capture', RecordedHttp::$sent[1]['url']);
        self::assertSame('paid', $this->call('cs', 'GET', '/api/ecommerce/orders/'.$card['id'])['payment_status']);

        // A failed card payment.
        $failed = $this->order('M-3');
        RecordedHttp::respond(200, ['id' => 'pi_3', 'client_secret' => 'pi_3_secret']);
        $this->call('cs', 'POST', '/api/payments/orders/'.$failed['id'].'/start', ['method' => 'card'], 201);
        $this->webhook('evt_b', 'payment_intent.payment_failed', ['id' => 'pi_3', 'last_payment_error' => ['message' => 'Your card was declined.']]);
        self::assertSame(['failed', 'Your card was declined.'], array_values(array_intersect_key($this->call('cs', 'GET', '/api/payments/orders/'.$failed['id'])['payments'][0], array_flip(['status', 'failure']))));
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/payments/orders/'.$transfer['id'].'/start', '{"method":"card"}'), 'cancelled orders take no payment');
        self::assertInvalid($this->callAs('cs', 'POST', '/api/payments/orders/'.$failed['id'].'/start', '{"method":"bitcoin"}'));

        // Storefront checkout asks for a payment method and starts it.
        $key = $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/api-keys", ['label' => 'Shop'], 201)['key'];
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $key];
        $this->client->request('POST', '/api/storefront/carts', server: $headers, content: '{}');
        $token = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
        self::assertSame(['card', 'bank_transfer', 'cash_on_delivery'], json_decode((string) $this->client->getResponse()->getContent(), true)['payment_methods']);
        $this->client->request('PUT', "/api/storefront/carts/$token", server: $headers, content: json_encode(['lines' => [['sku' => 'MUG', 'quantity' => 1]]]));
        $checkout = ['customer' => ['name' => 'Bo', 'email' => 'bo@example.test'], 'shipping_address' => ['name' => 'Bo', 'line1' => 'S 2', 'postal_code' => '2', 'city' => 'T', 'country' => 'LV'], 'accept_terms' => true];
        $this->client->request('POST', "/api/storefront/carts/$token/checkout", server: $headers, content: json_encode($checkout));
        self::assertSame(400, $this->client->getResponse()->getStatusCode(), 'a payment method is required');
        RecordedHttp::respond(200, ['id' => 'pi_web', 'client_secret' => 'pi_web_secret']);
        $this->client->request('POST', "/api/storefront/carts/$token/checkout", server: $headers, content: json_encode($checkout + ['payment_method' => 'card']));
        $placed = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([201, 'card', 'pi_web_secret'], [$this->client->getResponse()->getStatusCode(), $placed['payment']['method'], $placed['payment']['client_secret']]);
    }
}
