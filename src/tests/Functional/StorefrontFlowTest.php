<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Service\Ecommerce\WebhookDispatcher;
use App\Service\Security\SecretBox;
use App\Tests\Support\RecordedHttp;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, storefront and integration: channel API keys, CORS, the public catalog with caching, carts priced on the
 * server and checkout, webhooks through the outbox (signed, retried, dead, replayed) and the signed connector.
 */
final class StorefrontFlowTest extends ApiTestCase
{
    private int $channel;
    /** @var array<string, int> */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        RecordedHttp::reset();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        foreach (['cs' => ['ROLE_CUSTOMER_SERVICE'], 'shop' => ['ROLE_ECOMMERCE_MANAGER']] as $name => $roles) {
            $user = (new User())->setEmail($name.'@example.test')->setPasswordHash('x')->setRoles($roles);
            $entityManager->persist($user);
            $this->users[$name] = $user;
        }
        $entityManager->flush();
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', '{"enabled":true}'), $this->lastBody);
        $client = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'];
        $warehouse = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUP', 'name' => 'Supplier'], 201)['id'];
        foreach (['MUG' => '10.00', 'CAP' => '20.00', 'HIDDEN' => '5.00'] as $sku => $price) {
            $this->products[$sku] = $this->call('finance', 'POST', '/api/products', ['sku' => $sku, 'name' => $sku, 'currency' => 'EUR', 'unit_price' => $price], 201)['id'];
        }
        $po = $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $supplier, 'currency' => 'EUR', 'ordered_at' => '2026-11-01', 'items' => [['product_id' => $this->products['MUG'], 'quantity' => 80, 'unit_cost' => '3.00'], ['product_id' => $this->products['CAP'], 'quantity' => 2, 'unit_cost' => '3.00']]], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/purchase-orders/$po/receipts", ['warehouse_id' => $warehouse, 'received_at' => '2026-11-02', 'items' => [['product_id' => $this->products['MUG'], 'quantity' => 80], ['product_id' => $this->products['CAP'], 'quantity' => 2]]], 201);
        $item = $this->call('shop', 'POST', '/api/ecommerce/catalog/items', ['code' => 'mug', 'name' => 'Mug', 'description' => 'A *good* mug.'], 201)['id'];
        $this->call('shop', 'PUT', '/api/ecommerce/catalog/products/'.$this->products['MUG'], ['catalog_item_id' => $item]);
        $this->channel = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $client, 'warehouse_id' => $warehouse, 'prices_include_tax' => true], 201)['id'];
        $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/listings/".$this->products['MUG'], ['price' => '12.00', 'published' => true]);
        $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/listings/".$this->products['CAP'], ['price' => '24.00', 'published' => true]);
        $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/listings/".$this->products['HIDDEN'], ['price' => '6.00', 'published' => false]);
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    /** @param array<string, string> $headers */
    private function public(string $method, string $uri, string $body = '', array $headers = []): int
    {
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $server = ['CONTENT_TYPE' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $this->client->request($method, $uri, server: $server, content: $body);
        $this->lastBody = (string) $this->client->getResponse()->getContent();

        return $this->client->getResponse()->getStatusCode();
    }

    private function key(): string
    {
        return $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/api-keys", ['label' => 'Main storefront'], 201)['key'];
    }

    public function test_api_keys_cors_and_the_public_catalog(): void
    {
        self::assertSame(403, $this->callAs('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/api-keys", '{"label":"x"}'));
        $key = $this->key();
        self::assertMatchesRegularExpression('/^ck_[a-f0-9]{12}_[A-Za-z0-9_-]{43}$/', $key);
        $overview = $this->call('shop', 'GET', "/api/ecommerce/channels/{$this->channel}/integration");
        self::assertStringNotContainsString(substr($key, 16), json_encode($overview), 'the key is shown once');

        self::assertSame(401, $this->public('GET', '/api/storefront/catalog'));
        self::assertSame(401, $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => substr($key, 0, -1).'x']));
        self::assertSame(200, $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => $key]), $this->lastBody);
        $catalog = $this->json();
        self::assertSame(['mug', 'cap'], array_column($catalog, 'code'), 'hidden products are not offered');
        self::assertSame(['12.00', true, 50, true], [$catalog[0]['variants'][0]['price'], $catalog[0]['variants'][0]['in_stock'], $catalog[0]['variants'][0]['available'], $catalog[0]['variants'][0]['prices_include_tax']], 'availability is capped');
        self::assertSame(2, $catalog[1]['variants'][0]['available']);
        self::assertStringNotContainsString('unit_cost', $this->lastBody);
        $etag = (string) $this->client->getResponse()->headers->get('ETag');
        self::assertStringContainsString('max-age=60', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(304, $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => $key, 'If-None-Match' => $etag]));
        self::assertSame(200, $this->public('GET', '/api/storefront/catalog/mug', '', ['X-Api-Key' => $key]));
        self::assertSame(404, $this->public('GET', '/api/storefront/catalog/hidden', '', ['X-Api-Key' => $key]));

        // CORS: only origins the channel allows.
        self::assertInvalid($this->callAs('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/origins", '{"origins":["javascript:alert(1)"]}'));
        $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/origins", ['origins' => ['https://shop.example.com/']]);
        self::assertSame(204, $this->public('OPTIONS', '/api/storefront/catalog', '', ['Origin' => 'https://shop.example.com', 'Access-Control-Request-Method' => 'GET']));
        self::assertSame('https://shop.example.com', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
        self::assertStringContainsString('X-Api-Key', (string) $this->client->getResponse()->headers->get('Access-Control-Allow-Headers'));
        self::assertSame(403, $this->public('OPTIONS', '/api/storefront/catalog', '', ['Origin' => 'https://evil.example']));
        $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => $key, 'Origin' => 'https://shop.example.com']);
        self::assertSame('https://shop.example.com', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => $key, 'Origin' => 'https://evil.example']);
        self::assertNull($this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));

        // Body limit, revocation and the module switch.
        self::assertSame(413, $this->public('POST', '/api/storefront/carts', json_encode(['pad' => str_repeat('x', 70000)]), ['X-Api-Key' => $key]));
        $keyId = $this->call('shop', 'GET', "/api/ecommerce/channels/{$this->channel}/integration")['api_keys'][0]['id'];
        $this->call('shop', 'DELETE', "/api/ecommerce/channels/{$this->channel}/api-keys/$keyId");
        self::assertSame(401, $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => $key]));
        $fresh = $this->key();
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['allowed_roles' => ['ROLE_CUSTOMER_SERVICE']])), $this->lastBody);
        self::assertSame(200, $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => $fresh]), 'role limits do not apply to the public API');
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', '{"enabled":false}'));
        self::assertSame(404, $this->public('GET', '/api/storefront/catalog', '', ['X-Api-Key' => $fresh]));
    }

    public function test_carts_are_priced_on_the_server_and_check_out_once(): void
    {
        $key = $this->key();
        self::assertSame(201, $this->public('POST', '/api/storefront/carts', '{}', ['X-Api-Key' => $key]));
        $token = $this->json()['token'];
        $cart = "/api/storefront/carts/$token";
        self::assertSame(400, $this->public('PUT', $cart, json_encode(['lines' => [['sku' => 'HIDDEN', 'quantity' => 1]]]), ['X-Api-Key' => $key]));
        self::assertSame(400, $this->public('PUT', $cart, json_encode(['lines' => [['sku' => 'MUG', 'quantity' => 0]]]), ['X-Api-Key' => $key]));
        self::assertSame(200, $this->public('PUT', $cart, json_encode(['lines' => [['sku' => 'MUG', 'quantity' => 2, 'unit_price' => '0.01'], ['sku' => 'CAP', 'quantity' => 1]]]), ['X-Api-Key' => $key]), $this->lastBody);
        $priced = $this->json();
        self::assertSame(['48.00', '0.00', 'Tax is final once the shipping country is known.'], [$priced['total'], $priced['tax'], $priced['tax_note']], 'a price sent by the browser is ignored');
        self::assertSame(['24.00', '24.00'], array_column($priced['lines'], 'total'));
        self::assertSame(404, $this->public('GET', '/api/storefront/carts/'.str_repeat('a', 43), '', ['X-Api-Key' => $key]));

        self::assertSame(400, $this->public('POST', "$cart/checkout", json_encode(['customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => ['name' => 'Ann', 'line1' => 'S 1', 'postal_code' => '1', 'city' => 'T', 'country' => 'DE']]), ['X-Api-Key' => $key]), 'terms must be accepted');
        $checkout = ['customer' => ['name' => 'Ann', 'email' => 'ann@example.test', 'marketing_consent' => true], 'shipping_address' => ['name' => 'Ann', 'line1' => 'S 1', 'postal_code' => '1', 'city' => 'T', 'country' => 'DE'], 'accept_terms' => true];
        self::assertSame(201, $this->public('POST', "$cart/checkout", json_encode($checkout), ['X-Api-Key' => $key]), $this->lastBody);
        $placed = $this->json();
        self::assertSame(['WEB-000001', 'pending', '48.00'], [$placed['reference'], $placed['payment_status'], $placed['total']]);
        self::assertArrayNotHasKey('customer', $placed);
        self::assertSame(201, $this->public('POST', "$cart/checkout", json_encode($checkout), ['X-Api-Key' => $key]));
        self::assertSame('WEB-000001', $this->json()['reference'], 'checking out twice returns the same order');
        self::assertSame(409, $this->public('PUT', $cart, json_encode(['lines' => [['sku' => 'MUG', 'quantity' => 1]]]), ['X-Api-Key' => $key]));

        $orders = $this->call('cs', 'GET', '/api/ecommerce/orders');
        self::assertSame([['WEB-000001', 'DE']], array_map(static fn (array $order): array => [$order['external_order_id'], $order['shipping_country']], $orders));
        $customer = $this->call('cs', 'GET', '/api/ecommerce/customers/'.$orders[0]['customer_id']);
        self::assertSame([true, 'checkout'], [$customer['marketing_consent'], $customer['consent_source']]);
        // A short cart on a channel without backorders is refused at checkout.
        $this->public('POST', '/api/storefront/carts', '{}', ['X-Api-Key' => $key]);
        $short = $this->json()['token'];
        $this->public('PUT', "/api/storefront/carts/$short", json_encode(['lines' => [['sku' => 'CAP', 'quantity' => 2]]]), ['X-Api-Key' => $key]);
        self::assertSame(409, $this->public('POST', "/api/storefront/carts/$short/checkout", json_encode($checkout), ['X-Api-Key' => $key]));
        self::assertStringContainsString('does not accept backorders', $this->json()['error']);
    }

    public function test_webhooks_are_signed_retried_and_replayed(): void
    {
        self::assertInvalid($this->callAs('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/endpoints", json_encode(['url' => 'http://shop.example.com/hook', 'events' => ['order.created']])));
        self::assertInvalid($this->callAs('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/endpoints", json_encode(['url' => 'https://shop.example.com/hook', 'events' => ['order.exploded']])));
        $created = $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/endpoints", ['url' => 'https://shop.example.com/hook', 'events' => ['order.created', 'order.paid', 'stock.changed']], 201);
        $secret = $created['secret'];
        self::assertSame(substr($secret, -4), $created['endpoints'][0]['secret_hint']);

        $order = $this->call('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", ['external_order_id' => 'H-1', 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'S 1', 'lines' => [['sku' => 'CAP', 'quantity' => 1]]], 201);
        $queued = $this->call('shop', 'GET', "/api/ecommerce/channels/{$this->channel}/outbox");
        self::assertSame(['stock.changed', 'order.created'], array_column($queued, 'event'), 'newest first: the order, then the stock it reserved');

        $dispatcher = static::getContainer()->get(WebhookDispatcher::class);
        $now = new \DateTimeImmutable();
        RecordedHttp::respond(200);
        RecordedHttp::respond(500);
        self::assertSame(['delivered' => 1, 'failed' => 1, 'dead' => 0], $dispatcher->run($now));
        $first = RecordedHttp::$sent[0];
        $body = $first['options']['body'];
        $headers = implode("\n", $first['options']['headers'] ?? []);
        preg_match('/X-Crm-Signature: (\S+)/i', $headers, $match);
        self::assertTrue(SecretBox::verify($secret, $match[1] ?? null, $body, $now->getTimestamp()), 'signed with the endpoint secret');
        self::assertSame(['order.created', 'H-1', 'ann@example.test'], [json_decode($body, true)['event'], json_decode($body, true)['data']['external_order_id'], json_decode($body, true)['data']['customer']['email']]);
        self::assertStringNotContainsString('S 1', $body, 'addresses are not sent');
        self::assertSame(['delivered' => 0, 'failed' => 0, 'dead' => 0], $dispatcher->run($now), 'the failed one waits for its backoff');

        // It keeps failing until it is dead, then a manual retry sends it again.
        $later = $now;
        for ($attempt = 2; $attempt <= 8; ++$attempt) {
            $later = $later->modify('+13 hours');
            RecordedHttp::respond(503);
            $dispatcher->run($later);
        }
        $dead = $this->call('shop', 'GET', "/api/ecommerce/channels/{$this->channel}/outbox?status=dead");
        self::assertSame([8, 503], [$dead[0]['attempts'], $dead[0]['last_status_code']]);
        $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/outbox/".$dead[0]['id'].'/retry');
        RecordedHttp::respond(204);
        self::assertSame(1, static::getContainer()->get(WebhookDispatcher::class)->run($later)['delivered']);
        self::assertSame(409, $this->callAs('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/outbox/".$dead[0]['id'].'/retry'));
        $log = $this->call('shop', 'GET', "/api/ecommerce/channels/{$this->channel}/sync-log");
        self::assertSame(['ok', 'failed'], [$log[0]['status'], $log[1]['status']]);

        // Paying publishes order.paid; a full sync queues stock and prices.
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/payment', ['reference' => 'psp_1']);
        self::assertSame('order.paid', $this->call('shop', 'GET', "/api/ecommerce/channels/{$this->channel}/outbox?status=pending")[0]['event']);
        self::assertSame(1, $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/sync")['queued'], 'the endpoint takes stock, not prices');
    }

    public function test_the_signed_connector_imports_and_cancels_orders(): void
    {
        $order = json_encode(['external_order_id' => 'PL-1', 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'S 1', 'lines' => [['sku' => 'MUG', 'quantity' => 1, 'unit_price' => '12.00']]]);
        self::assertSame(401, $this->public('POST', '/api/connectors/web/orders', $order, ['X-Crm-Signature' => SecretBox::sign('guess', time(), $order)]), 'no secret yet');
        $secret = $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->channel}/connector-secret", [], 201)['secret'];
        self::assertSame(401, $this->public('POST', '/api/connectors/web/orders', $order, ['X-Crm-Signature' => SecretBox::sign('wrong', time(), $order)]));
        self::assertSame(401, $this->public('POST', '/api/connectors/web/orders', $order, ['X-Crm-Signature' => SecretBox::sign($secret, time() - 600, $order)]), 'too old');
        self::assertSame(401, $this->public('POST', '/api/connectors/nope/orders', $order, ['X-Crm-Signature' => SecretBox::sign($secret, time(), $order)]));
        self::assertSame(201, $this->public('POST', '/api/connectors/web/orders', $order, ['X-Crm-Signature' => SecretBox::sign($secret, time(), $order)]), $this->lastBody);
        self::assertSame(['PL-1', false], [$this->json()['external_order_id'], $this->json()['duplicate']]);
        self::assertSame(200, $this->public('POST', '/api/connectors/web/orders', $order, ['X-Crm-Signature' => SecretBox::sign($secret, time(), $order)]));
        self::assertTrue($this->json()['duplicate']);
        $bad = json_encode(['external_order_id' => 'PL-2', 'lines' => []]);
        self::assertSame(400, $this->public('POST', '/api/connectors/web/orders', $bad, ['X-Crm-Signature' => SecretBox::sign($secret, time(), $bad)]));
        $cancel = json_encode(['external_order_id' => 'PL-1', 'reason' => 'Cancelled by the buyer on the marketplace.']);
        self::assertSame(200, $this->public('POST', '/api/connectors/web/cancellations', $cancel, ['X-Crm-Signature' => SecretBox::sign($secret, time(), $cancel)]), $this->lastBody);
        self::assertSame('cancelled', $this->json()['status']);
        $log = $this->call('shop', 'GET', "/api/ecommerce/channels/{$this->channel}/sync-log");
        self::assertSame([['order_cancel', 'ok'], ['order_import', 'refused'], ['order_import', 'ok'], ['order_import', 'ok'], ['order_import', 'refused'], ['order_import', 'refused']], array_map(static fn (array $entry): array => [$entry['kind'], $entry['status']], $log));
        self::assertSame('connector:WEB', $this->call('cs', 'GET', '/api/ecommerce/orders/'.$this->call('cs', 'GET', '/api/ecommerce/orders')[0]['id'])['events'][0]['actor']);
    }
}
