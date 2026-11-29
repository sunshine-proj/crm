<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Service\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, fulfilment: shipping rates at checkout, reservation over several warehouses by priority, the packing
 * queue, pick lists, scan checks, packing with dispatch and tracking, backorders served when stock arrives, and a 3PL
 * partner receiving requests and confirming shipments and stock levels.
 */
final class FulfilmentFlowTest extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        foreach (['cs' => ['ROLE_CUSTOMER_SERVICE'], 'shop' => ['ROLE_ECOMMERCE_MANAGER']] as $name => $roles) {
            $user = (new User())->setEmail($name.'@example.test')->setPasswordHash('x')->setRoles($roles);
            $entityManager->persist($user);
            $this->users[$name] = $user;
        }
        $entityManager->flush();
        foreach (['ecommerce', 'fulfilment'] as $module) {
            self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/'.$module, '{"enabled":true}'), $this->lastBody);
        }
        $this->ids['client'] = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'];
        foreach (['MAIN', 'WEST', 'TPL'] as $code) {
            $this->ids[$code] = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => $code, 'name' => $code], 201)['id'];
        }
        $this->ids['supplier'] = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUP', 'name' => 'Supplier'], 201)['id'];
        foreach (['MUG' => '4006381333931', 'CAP' => null] as $sku => $barcode) {
            $this->ids[$sku] = $this->call('finance', 'POST', '/api/products', ['sku' => $sku, 'name' => $sku, 'currency' => 'EUR', 'unit_price' => '10.00'], 201)['id'];
            $this->call('shop', 'PUT', '/api/ecommerce/catalog/products/'.$this->ids[$sku], ['weight_grams' => 400, 'barcode' => $barcode]);
        }
        $this->receive('MAIN', ['MUG' => 2]);
        $this->receive('WEST', ['MUG' => 5]);
        $this->ids['channel'] = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->ids['client'], 'warehouse_id' => $this->ids['MAIN'], 'allow_backorders' => true], 201)['id'];
        foreach (['MUG', 'CAP'] as $sku) {
            $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->ids['channel']}/listings/".$this->ids[$sku], ['price' => '10.00', 'published' => true]);
        }
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    /** @param array<string, int> $quantities */
    private function receive(string $warehouse, array $quantities): void
    {
        $items = array_map(fn (string $sku, int $quantity): array => ['product_id' => $this->ids[$sku], 'quantity' => $quantity, 'unit_cost' => '2.00'], array_keys($quantities), $quantities);
        $po = $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $this->ids['supplier'], 'currency' => 'EUR', 'ordered_at' => '2026-11-01', 'items' => $items], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/purchase-orders/$po/receipts", ['warehouse_id' => $this->ids[$warehouse], 'received_at' => '2026-11-02', 'items' => array_map(static fn (array $item): array => ['product_id' => $item['product_id'], 'quantity' => $item['quantity']], $items)], 201);
    }

    private function order(string $id, array $lines, bool $paid = true): array
    {
        return $this->call('cs', 'POST', "/api/ecommerce/channels/{$this->ids['channel']}/orders", ['external_order_id' => $id, 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => ['name' => 'Ann', 'line1' => 'S 1', 'postal_code' => '1', 'city' => 'Berlin', 'country' => 'DE'], 'lines' => $lines] + ($paid ? ['payment' => ['reference' => 'psp-'.$id]] : []), 201);
    }

    private function signed(string $uri, array $body, string $secret): int
    {
        $payload = json_encode($body);
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CRM_SIGNATURE' => SecretBox::sign($secret, time(), $payload)], content: $payload);
        $this->lastBody = (string) $this->client->getResponse()->getContent();

        return $this->client->getResponse()->getStatusCode();
    }

    public function test_shipping_rates_at_checkout(): void
    {
        self::assertSame(403, $this->callAs('cs', 'PUT', '/api/fulfilment/shipping-methods', '{}'));
        self::assertInvalid($this->callAs('shop', 'PUT', '/api/fulfilment/shipping-methods', json_encode(['code' => 'std', 'name' => 'Standard', 'carrier' => 'pigeon', 'rates' => [['price' => '4.90']]])));
        $this->call('shop', 'PUT', '/api/fulfilment/shipping-methods', ['code' => 'std', 'name' => 'Standard', 'carrier' => 'manual', 'rates' => [
            ['countries' => ['DE', 'AT'], 'max_weight_grams' => 1000, 'price' => '4.90'],
            ['countries' => ['DE', 'AT'], 'min_weight_grams' => 1000, 'price' => '9.90'],
            ['countries' => ['DE'], 'min_order' => '50.00', 'price' => '0.00'],
        ]]);
        $this->call('shop', 'PUT', '/api/fulfilment/shipping-methods', ['code' => 'express', 'name' => 'Express', 'carrier' => 'manual', 'position' => 2, 'rates' => [['countries' => ['DE'], 'price' => '14.00']]]);
        $key = $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->ids['channel']}/api-keys", ['label' => 'Shop'], 201)['key'];
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_API_KEY' => $key];
        $this->client->request('POST', '/api/storefront/carts', server: $headers, content: '{}');
        $token = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
        $put = function (array $body) use ($token, $headers): array {
            $this->client->request('PUT', "/api/storefront/carts/$token", server: $headers, content: json_encode($body));
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

            return json_decode((string) $this->client->getResponse()->getContent(), true);
        };
        $light = $put(['lines' => [['sku' => 'MUG', 'quantity' => 2]], 'country' => 'DE']);
        self::assertSame([['std', '4.90'], ['express', '14.00']], array_map(static fn (array $q): array => [$q['code'], $q['price']], $light['shipping_methods']), '800 g');
        self::assertSame(['std', '4.90', '24.90'], [$light['shipping_method'], $light['shipping'], $light['total']]);
        $heavy = $put(['lines' => [['sku' => 'MUG', 'quantity' => 3]], 'country' => 'AT', 'shipping_method' => 'std']);
        self::assertSame([['std', '9.90']], array_map(static fn (array $q): array => [$q['code'], $q['price']], $heavy['shipping_methods']), '1200 g to Austria');
        $free = $put(['lines' => [['sku' => 'MUG', 'quantity' => 6]], 'country' => 'DE', 'shipping_method' => 'express']);
        self::assertSame(['express', '14.00', '0.00'], [$free['shipping_method'], $free['shipping'], $free['shipping_methods'][0]['price']], 'the chosen method is kept; standard is free over 50.00');
        $nowhere = $put(['lines' => [['sku' => 'MUG', 'quantity' => 1]], 'country' => 'US']);
        self::assertSame([[], 'No shipping method delivers this order to US.'], [$nowhere['shipping_methods'], $nowhere['problems'][0]]);
        $this->client->request('POST', "/api/storefront/carts/$token/checkout", server: $headers, content: json_encode(['customer' => ['name' => 'A', 'email' => 'a@example.test'], 'shipping_address' => ['name' => 'A', 'line1' => 'S', 'postal_code' => '1', 'city' => 'NY', 'country' => 'US'], 'accept_terms' => true]));
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
    }

    public function test_several_warehouses_queue_pick_scan_and_pack(): void
    {
        self::assertInvalid($this->callAs('shop', 'PUT', "/api/fulfilment/channels/{$this->ids['channel']}/warehouses", json_encode(['warehouses' => [['warehouse_id' => $this->ids['MAIN']]]])), 'the main warehouse comes first anyway');
        $this->call('shop', 'PUT', "/api/fulfilment/channels/{$this->ids['channel']}/warehouses", ['warehouses' => [['warehouse_id' => $this->ids['WEST'], 'priority' => 1]]]);
        self::assertSame(7, array_column($this->call('cs', 'GET', "/api/ecommerce/channels/{$this->ids['channel']}/availability"), 'sellable', 'sku')['MUG'], 'stock of both warehouses is offered');

        $order = $this->order('F-1', [['sku' => 'MUG', 'quantity' => 4]]);
        self::assertStringContainsString('MAIN: 2 × MUG; WEST: 2 × MUG', $order['events'][1]['message']);
        $unpaid = $this->order('F-2', [['sku' => 'MUG', 'quantity' => 1]], false);
        $queue = $this->call('inventory', 'GET', "/api/fulfilment/warehouses/{$this->ids['MAIN']}/queue");
        self::assertSame(['F-1'], array_column($queue, 'external_order_id'), 'unpaid online orders wait');
        $salesOrder = $order['sales_order_id'];
        self::assertSame(403, $this->callAs('cs', 'GET', "/api/fulfilment/warehouses/{$this->ids['MAIN']}/queue"));

        $list = $this->call('inventory', 'POST', '/api/fulfilment/pick-lists', ['warehouse_id' => $this->ids['MAIN'], 'sales_order_ids' => [$salesOrder]], 201);
        self::assertSame([['MUG', 4]], array_map(static fn (array $line): array => [$line['sku'], $line['quantity']], $list['lines']));
        self::assertSame(409, $this->callAs('inventory', 'POST', '/api/fulfilment/pick-lists', json_encode(['warehouse_id' => $this->ids['MAIN'], 'sales_order_ids' => [$salesOrder]])), 'one pick list per order');
        self::assertInvalid($this->callAs('inventory', 'POST', '/api/fulfilment/pick-lists/'.$list['id'].'/picked', json_encode(['picked' => [$this->ids['MUG'] => 9]])));
        self::assertSame('picked', $this->call('inventory', 'POST', '/api/fulfilment/pick-lists/'.$list['id'].'/picked', ['picked' => [$this->ids['MUG'] => 4]])['status']);

        // Scan checks: the barcode or SKU must be on the order, and never more than is left.
        $scan = "/api/fulfilment/orders/$salesOrder/scan";
        self::assertSame(409, $this->callAs('inventory', 'POST', $scan, '{"code":"CAP"}'));
        self::assertSame(409, $this->callAs('inventory', 'POST', $scan, '{"code":"NOPE"}'));
        self::assertSame(['MUG', 2, 4], array_values(array_intersect_key($this->call('inventory', 'POST', $scan, ['code' => '4006381333931', 'scanned' => ['MUG']]), array_flip(['sku', 'scanned', 'quantity']))));
        self::assertSame(409, $this->callAs('inventory', 'POST', $scan, json_encode(['code' => 'MUG', 'scanned' => ['MUG', 'MUG', 'MUG', 'MUG']])));

        // Two parcels: two mugs from MAIN, two from WEST.
        self::assertSame(409, $this->callAs('inventory', 'POST', "/api/fulfilment/orders/$salesOrder/pack", json_encode(['warehouse_id' => $this->ids['MAIN'], 'scans' => ['MUG', 'MUG', 'MUG']])), 'MAIN holds only two');
        $first = $this->call('inventory', 'POST', "/api/fulfilment/orders/$salesOrder/pack", ['warehouse_id' => $this->ids['MAIN'], 'scans' => ['4006381333931', 'MUG'], 'carrier' => 'manual', 'tracking_number' => 'TRK-001', 'tracking_url' => 'https://track.example/TRK-001', 'weight_grams' => 900], 201);
        self::assertSame(['manual', 'TRK-001', 2], [$first['carrier'], $first['tracking_number'], $first['left'][0]['quantity']]);
        self::assertSame('partially_shipped', $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id'])['fulfilment']);
        $this->call('inventory', 'POST', "/api/fulfilment/orders/$salesOrder/pack", ['warehouse_id' => $this->ids['WEST'], 'scans' => ['MUG', 'MUG']], 201);
        $done = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
        self::assertSame(['shipped', 0], [$done['fulfilment'], $done['lines'][0]['reserved']]);
        self::assertStringContainsString('manual TRK-001', implode(' ', array_column($done['events'], 'message')));
        self::assertSame([], $this->call('inventory', 'GET', '/api/fulfilment/pick-lists'), 'the pick list closed');
        $stock = array_column(array_filter($this->call('user', 'GET', '/api/inventory/stock'), static fn (array $row): bool => $row['sku'] === 'MUG'), 'quantity_on_hand', 'warehouse_code');
        self::assertSame(['WEST' => 3], $stock, 'MAIN is empty and drops out of the list');
        self::assertSame(1, $this->call('cs', 'GET', '/api/ecommerce/orders/'.$unpaid['id'])['lines'][0]['reserved'], 'the unpaid order still holds its mug in WEST');
    }

    public function test_backorders_are_served_first_come_first_served(): void
    {
        $first = $this->order('B-1', [['sku' => 'CAP', 'quantity' => 2]]);
        $second = $this->order('B-2', [['sku' => 'CAP', 'quantity' => 2]]);
        self::assertTrue($first['waiting_for_stock']);
        $this->receive('MAIN', ['CAP' => 3]);
        self::assertSame([2, 0], [$this->call('cs', 'GET', '/api/ecommerce/orders/'.$first['id'])['lines'][0]['reserved'], $this->call('cs', 'GET', '/api/ecommerce/orders/'.$first['id'])['lines'][0]['waiting']]);
        self::assertSame([1, 1], [$this->call('cs', 'GET', '/api/ecommerce/orders/'.$second['id'])['lines'][0]['reserved'], $this->json()['lines'][0]['waiting']]);
        $this->call('admin', 'POST', '/api/inventory/adjustments', ['product_id' => $this->ids['CAP'], 'warehouse_id' => $this->ids['MAIN'], 'quantity_delta' => 1, 'reason' => 'Found'], 201);
        self::assertSame(2, $this->call('cs', 'GET', '/api/ecommerce/orders/'.$second['id'])['lines'][0]['reserved']);
    }

    public function test_a_3pl_partner_receives_requests_and_confirms_shipments_and_stock(): void
    {
        self::assertSame(403, $this->callAs('inventory', 'POST', '/api/fulfilment/partners', '{}'));
        self::assertInvalid($this->callAs('admin', 'POST', '/api/fulfilment/partners', json_encode(['code' => 'acme', 'name' => 'Acme Logistics', 'kind' => '3pl', 'warehouse_id' => $this->ids['TPL'], 'url' => 'http://acme.example/hook'])));
        $partner = $this->call('admin', 'POST', '/api/fulfilment/partners', ['code' => 'acme', 'name' => 'Acme Logistics', 'kind' => '3pl', 'warehouse_id' => $this->ids['TPL'], 'url' => 'https://acme.example/hook'], 201);
        $secret = $partner['secret'];
        $this->call('shop', 'PUT', "/api/fulfilment/channels/{$this->ids['channel']}/warehouses", ['warehouses' => [['warehouse_id' => $this->ids['TPL'], 'priority' => 1]]]);

        // The partner reports its stock; it is booked as adjustments.
        self::assertSame(401, $this->signed('/api/connectors/fulfilment/ACME/stock', ['items' => [['sku' => 'CAP', 'quantity' => 5]]], 'wrong'));
        self::assertSame(200, $this->signed('/api/connectors/fulfilment/ACME/stock', ['items' => [['sku' => 'CAP', 'quantity' => 5], ['sku' => 'NOPE', 'quantity' => 1]]], $secret), $this->lastBody);
        self::assertSame([['CAP', 'ok', 5], ['NOPE', 'refused', null]], array_map(static fn (array $item): array => [$item['sku'], $item['status'], $item['change'] ?? null], $this->json()['items']));

        // A paid order held at the partner sends one fulfilment request.
        $order = $this->order('P-1', [['sku' => 'CAP', 'quantity' => 2]]);
        $requests = $this->call('inventory', 'GET', '/api/fulfilment/partners')[0]['requests'];
        self::assertSame([[$order['order_number'], 'pending']], array_map(static fn (array $request): array => [$request['order_number'], $request['status']], $requests));
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/allocate');
        self::assertCount(1, $this->call('inventory', 'GET', '/api/fulfilment/partners')[0]['requests'], 'never twice');
        // Stock cannot be reported below what is reserved there.
        self::assertSame('refused', ($this->signed('/api/connectors/fulfilment/ACME/stock', ['items' => [['sku' => 'CAP', 'quantity' => 1]]], $secret) === 200 ? $this->json() : [])['items'][0]['status']);

        // The partner confirms the shipment: recorded, dispatched from its warehouse, tracked.
        self::assertSame(404, $this->signed('/api/connectors/fulfilment/ACME/shipments', ['order_number' => 'SO-NOPE', 'lines' => []], $secret));
        self::assertSame(201, $this->signed('/api/connectors/fulfilment/ACME/shipments', ['order_number' => $order['order_number'], 'tracking_number' => 'ACME123', 'lines' => [['sku' => 'CAP', 'quantity' => 2]]], $secret), $this->lastBody);
        $shipped = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
        self::assertSame(['shipped', 0], [$shipped['fulfilment'], $shipped['lines'][0]['reserved']]);
        self::assertContains('partner:ACME', array_column($shipped['events'], 'actor'));
        self::assertSame(409, $this->signed('/api/connectors/fulfilment/ACME/shipments', ['order_number' => $order['order_number'], 'lines' => [['sku' => 'CAP', 'quantity' => 1]]], $secret), 'nothing left to ship');
    }
}
