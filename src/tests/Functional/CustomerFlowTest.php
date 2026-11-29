<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, customers: guests matched by email, structured addresses and destination country on orders, B2B accounts
 * billing their business client, marketing consent with history, data export and erasure that keeps the orders.
 */
final class CustomerFlowTest extends ApiTestCase
{
    /** @var array{client: int, business: int, channel: int} */
    private array $fixture;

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
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', '{"enabled":true}'), $this->lastBody);
        $client = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'];
        $business = $this->call('admin', 'POST', '/api/clients', ['title' => 'Bistro Ltd', 'notes' => 'n'], 201)['id'];
        $warehouse = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        $this->call('finance', 'POST', '/api/products', ['sku' => 'MUG', 'name' => 'Mug', 'currency' => 'EUR', 'unit_price' => '8.00'], 201);
        $channel = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $client, 'warehouse_id' => $warehouse, 'allow_backorders' => true], 201)['id'];
        $this->fixture = ['client' => $client, 'business' => $business, 'channel' => $channel];
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    private function address(array $fields = []): array
    {
        return $fields + ['name' => 'Ann Buyer', 'line1' => 'Rue Neuve 5', 'postal_code' => '1000', 'city' => 'Brussels', 'country' => 'be'];
    }

    private function import(string $id, array $customer, array $extra = [], int $expected = 201): array
    {
        return $this->call('cs', 'POST', '/api/ecommerce/channels/'.$this->fixture['channel'].'/orders', $extra + ['external_order_id' => $id, 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => $customer, 'shipping_address' => $this->address(), 'lines' => [['sku' => 'MUG', 'quantity' => 1, 'unit_price' => '8.00']]], $expected);
    }

    public function test_guests_are_matched_by_email_and_orders_keep_structured_addresses(): void
    {
        self::assertInvalid($this->callAs('cs', 'POST', '/api/ecommerce/channels/'.$this->fixture['channel'].'/orders', json_encode(['external_order_id' => 'X', 'placed_at' => '2026-11-28', 'customer' => ['name' => 'A', 'email' => 'a@example.test'], 'shipping_address' => $this->address(['country' => 'Belgium']), 'lines' => [['sku' => 'MUG', 'quantity' => 1, 'unit_price' => '8.00']]])));
        $first = $this->import('W-1', ['name' => 'Ann Buyer', 'email' => 'Ann@Example.test', 'phone' => '+32 2 123 45 67', 'marketing_consent' => true], ['billing_address' => $this->address(['company' => 'Home office', 'line1' => 'Avenue Louise 1'])]);
        self::assertSame(['BE', 'consumer', 'Webshop customers', 'Home office'], [$first['shipping_country'], $first['customer_type'], $first['bill_to'], $first['billing_address']['company']]);
        self::assertSame("Ann Buyer\nRue Neuve 5\n1000 Brussels\nBE", $first['shipping_address']);
        $second = $this->import('W-2', ['name' => 'Ann B.', 'email' => 'ann@example.test']);
        self::assertSame($first['customer_id'], $second['customer_id'], 'the same email is the same customer');
        self::assertSame('Ann B.', $second['customer_name'], 'the order keeps the name as given');
        // Free-text addresses still work for channels without structured data.
        $legacy = $this->import('W-3', ['name' => 'Bob', 'email' => 'bob@example.test'], ['shipping_address' => "Somewhere 1\nTown"]);
        self::assertNull($legacy['shipping_country']);

        $customers = $this->call('cs', 'GET', '/api/ecommerce/customers?q=ann');
        self::assertSame([['Ann Buyer', 'ann@example.test', '+32 2 123 45 67', true, true, 2]], array_map(static fn (array $c): array => [$c['name'], $c['email'], $c['phone'], $c['guest'], $c['marketing_consent'], $c['orders']], $customers));
        self::assertCount(2, $this->call('cs', 'GET', '/api/ecommerce/customers'));
        self::assertCount(2, $this->call('cs', 'GET', '/api/ecommerce/orders?customer_id='.$first['customer_id']));
        self::assertSame(403, $this->callAs('user', 'GET', '/api/ecommerce/customers'));
    }

    public function test_business_accounts_bill_their_client(): void
    {
        $customer = $this->call('cs', 'POST', '/api/ecommerce/customers', ['name' => 'Chef Carla', 'email' => 'carla@bistro.test', 'client_id' => $this->fixture['business']], 201);
        self::assertSame(['business', 'Bistro Ltd'], [$customer['type'], $customer['client_title']]);
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/ecommerce/customers', json_encode(['name' => 'Again', 'email' => 'CARLA@bistro.test'])));
        self::assertInvalid($this->callAs('cs', 'POST', '/api/ecommerce/customers', json_encode(['name' => 'X', 'email' => 'x@example.test', 'client_id' => 999])));
        self::assertInvalid($this->callAs('cs', 'POST', '/api/ecommerce/customers', json_encode(['name' => 'X', 'email' => 'x@example.test', 'phone' => 'call me'])));
        $order = $this->import('B-1', ['name' => 'Chef Carla', 'email' => 'carla@bistro.test']);
        self::assertSame(['business', 'Bistro Ltd'], [$order['customer_type'], $order['bill_to']]);
        self::assertSame(409, $this->callAs('admin', 'DELETE', '/api/clients/'.$this->fixture['business']), 'a client with orders and customer accounts stays');
    }

    public function test_addresses_and_consent_history(): void
    {
        $id = $this->call('cs', 'POST', '/api/ecommerce/customers', ['name' => 'Dana', 'email' => 'dana@example.test'], 201)['id'];
        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/customers/$id/addresses", json_encode($this->address(['kind' => 'office']))));
        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/customers/$id/addresses", json_encode(['kind' => 'shipping', 'name' => 'Dana'])));
        $this->call('cs', 'POST', "/api/ecommerce/customers/$id/addresses", $this->address(['kind' => 'shipping', 'is_default' => true]), 201);
        $two = $this->call('cs', 'POST', "/api/ecommerce/customers/$id/addresses", $this->address(['kind' => 'shipping', 'line1' => 'Second 2', 'is_default' => true]), 201);
        self::assertSame([false, true], array_column($two['addresses'], 'is_default'), 'one default per kind');
        $edited = $this->call('cs', 'PUT', "/api/ecommerce/customers/$id/addresses/".$two['addresses'][1]['id'], $this->address(['line1' => 'Second 3']));
        self::assertSame('Second 3', $edited['addresses'][1]['line1']);
        self::assertSame(204, $this->callAs('cs', 'DELETE', "/api/ecommerce/customers/$id/addresses/".$two['addresses'][0]['id']));
        self::assertSame(404, $this->callAs('cs', 'DELETE', "/api/ecommerce/customers/".($id + 1)."/addresses/".$two['addresses'][1]['id']));

        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/customers/$id/consent", '{"granted":"yes"}'));
        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/customers/$id/consent", '{"granted":true,"source":"rumour"}'));
        $this->call('cs', 'POST', "/api/ecommerce/customers/$id/consent", ['granted' => true, 'source' => 'checkout']);
        $withdrawn = $this->call('cs', 'POST', "/api/ecommerce/customers/$id/consent", ['granted' => false, 'source' => 'unsubscribe']);
        self::assertSame([false, 'unsubscribe'], [$withdrawn['marketing_consent'], $withdrawn['consent_source']]);
        self::assertSame([[false, 'unsubscribe'], [true, 'checkout']], array_map(static fn (array $r): array => [$r['granted'], $r['source']], $withdrawn['consent_history']));
    }

    public function test_export_and_erasure_keep_orders_but_not_the_person(): void
    {
        $order = $this->import('E-1', ['name' => 'Eve Private', 'email' => 'eve@example.test', 'marketing_consent' => true], ['billing_address' => $this->address(['name' => 'Eve Private'])]);
        $id = $order['customer_id'];
        $this->call('cs', 'POST', "/api/ecommerce/customers/$id/addresses", $this->address(['kind' => 'billing', 'name' => 'Eve Private']), 201);

        self::assertSame(200, $this->callAs('cs', 'GET', "/api/ecommerce/customers/$id/export"));
        self::assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $export = $this->json();
        self::assertSame(['eve@example.test', 1, 1, 'E-1', 'MUG'], [$export['customer']['email'], count($export['addresses']), count($export['consent_history']), $export['orders'][0]['order_id'], $export['orders'][0]['lines'][0]['sku']]);

        self::assertSame(403, $this->callAs('cs', 'POST', "/api/ecommerce/customers/$id/erase", '{"reference":"GDPR-1"}'));
        self::assertSame(409, $this->callAs('shop', 'POST', "/api/ecommerce/customers/$id/erase", '{"reference":"GDPR-1"}'), 'the order is still open');
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/cancel', ['reason' => 'Customer asked']);
        self::assertInvalid($this->callAs('shop', 'POST', "/api/ecommerce/customers/$id/erase", '{}'));
        $erased = $this->call('shop', 'POST', "/api/ecommerce/customers/$id/erase", ['reference' => 'GDPR-1']);
        // Erasure is audit-logged without personal data.
        $entry = array_values(array_filter($this->auditRecords(), static fn (array $record): bool => $record['message'] === 'Customer data erased.'))[0] ?? null;
        self::assertNotNull($entry);
        self::assertStringNotContainsString('eve@', strtolower(json_encode($entry)));
        self::assertStringNotContainsString('private', strtolower(json_encode($entry)));
        self::assertSame(['Erased customer', "erased-$id@erased.invalid", false, []], [$erased['name'], $erased['email'], $erased['marketing_consent'], $erased['addresses']]);
        self::assertNotNull($erased['erased_at']);
        self::assertSame([false, 'erasure'], [$erased['consent_history'][0]['granted'], $erased['consent_history'][0]['source']]);

        $kept = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
        self::assertSame(['Erased customer', 'Erased', null, '8.00', 'BE', 'MUG'], [$kept['customer_name'], $kept['shipping_address'], $kept['billing_address'], $kept['total'], $kept['shipping_country'], $kept['lines'][0]['sku']]);
        self::assertStringNotContainsString('Eve', json_encode($this->call('cs', 'GET', "/api/ecommerce/customers/$id/export")));
        self::assertSame(409, $this->callAs('cs', 'PUT', "/api/ecommerce/customers/$id", json_encode(['name' => 'Eve', 'email' => 'eve@example.test'])));
        self::assertSame(409, $this->callAs('shop', 'POST', "/api/ecommerce/customers/$id/erase", '{"reference":"again"}'));
        self::assertSame([], $this->call('cs', 'GET', '/api/ecommerce/customers?q=eve'));
        // A new order with the same email is a new customer.
        self::assertNotSame($id, $this->import('E-2', ['name' => 'Eve', 'email' => 'eve@example.test'])['customer_id']);
    }
}
