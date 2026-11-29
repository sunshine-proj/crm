<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, promotions: discount codes and automatic promotions worked out on the server, usage limits per code and
 * per customer, free shipping, buy X get Y, and uses released when an order is cancelled.
 */
final class PromotionFlowTest extends ApiTestCase
{
    private int $channel;
    /** @var array<string, int> */
    private array $products = [];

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
        $warehouse = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        foreach (['MUG' => '10.00', 'CAP' => '20.00', 'PEN' => '2.00'] as $sku => $price) {
            $this->products[$sku] = $this->call('finance', 'POST', '/api/products', ['sku' => $sku, 'name' => $sku, 'currency' => 'EUR', 'unit_price' => $price], 201)['id'];
        }
        $this->channel = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $client, 'warehouse_id' => $warehouse, 'allow_backorders' => true], 201)['id'];
        foreach ($this->products as $sku => $id) {
            $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->channel}/listings/$id", ['price' => ['MUG' => '10.00', 'CAP' => '20.00', 'PEN' => '2.00'][$sku], 'published' => true]);
        }
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    private function order(string $id, array $lines, array $extra = [], string $email = 'ann@example.test', int $expected = 201): array
    {
        return $this->call('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", $extra + ['external_order_id' => $id, 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => $email], 'shipping_address' => 'Street 1', 'lines' => $lines, 'shipping' => ['amount' => '4.95']], $expected);
    }

    public function test_codes_and_automatic_promotions(): void
    {
        self::assertSame(404, $this->callAs('cs', 'GET', '/api/promotions'), 'the module is off');
        $this->order('P-0', [['sku' => 'MUG', 'quantity' => 1]], ['promotion_code' => 'NOPE'], expected: 409);
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/promotions', '{"enabled":true}'), $this->lastBody);

        self::assertSame(403, $this->callAs('cs', 'POST', '/api/promotions', '{}'));
        self::assertInvalid($this->callAs('shop', 'POST', '/api/promotions', json_encode(['name' => 'Bad', 'kind' => 'percentage', 'percent' => '150'])));
        self::assertInvalid($this->callAs('shop', 'POST', '/api/promotions', json_encode(['name' => 'Bad', 'kind' => 'fixed', 'amount' => '5.00'])), 'fixed needs a currency');
        self::assertInvalid($this->callAs('shop', 'POST', '/api/promotions', json_encode(['name' => 'Bad', 'kind' => 'buy_x_get_y', 'buy_quantity' => 2, 'get_quantity' => 1])), 'needs products');
        $this->call('shop', 'POST', '/api/promotions', ['name' => 'Welcome', 'code' => 'welcome10', 'kind' => 'percentage', 'percent' => '10', 'usage_limit' => 2, 'per_customer_limit' => 1], 201);
        self::assertSame(409, $this->callAs('shop', 'POST', '/api/promotions', json_encode(['name' => 'Again', 'code' => 'WELCOME10', 'kind' => 'free_shipping'])));
        $this->call('shop', 'POST', '/api/promotions', ['name' => 'Free shipping over 30', 'kind' => 'free_shipping', 'minimum_order' => '30.00', 'currency' => 'EUR'], 201);
        $this->call('shop', 'POST', '/api/promotions', ['name' => 'Pens 3 for 2', 'kind' => 'buy_x_get_y', 'buy_quantity' => 2, 'get_quantity' => 1, 'product_ids' => [$this->products['PEN']]], 201);

        // 10 % off with the code, free shipping (goods 30.00 or more), 3 for 2 on pens (one pen free).
        $order = $this->order('P-1', [['sku' => 'CAP', 'quantity' => 1], ['sku' => 'MUG', 'quantity' => 1], ['sku' => 'PEN', 'quantity' => 3]], ['promotion_code' => ' welcome10 ']);
        self::assertSame(['5.60', 'WELCOME10', '0.00', '30.40'], [$order['totals']['discount'], $order['totals']['discount_code'], $order['totals']['shipping_gross'], $order['totals']['gross']], '3.60 + 2.00 off; shipping free');
        self::assertSame('promotion', $order['events'][1]['type']);
        self::assertStringContainsString('WELCOME10 (−3.60)', $order['events'][1]['message']);
        // A small order: no free shipping, and the customer has used the code once already.
        $this->order('P-2', [['sku' => 'MUG', 'quantity' => 1]], ['promotion_code' => 'WELCOME10'], expected: 409);
        $small = $this->order('P-2', [['sku' => 'MUG', 'quantity' => 1]]);
        self::assertSame(['0.00', '14.95'], [$small['totals']['discount'], $small['totals']['gross']]);
        $other = $this->order('P-3', [['sku' => 'MUG', 'quantity' => 1]], ['promotion_code' => 'WELCOME10'], 'bob@example.test');
        self::assertSame('1.00', $other['totals']['discount']);
        $this->order('P-4', [['sku' => 'MUG', 'quantity' => 1]], ['promotion_code' => 'WELCOME10'], 'cara@example.test', 409);
        self::assertStringContainsString('used up', $this->json()['error']);
        self::assertSame(2, array_column($this->call('cs', 'GET', '/api/promotions'), 'times_used', 'code')['WELCOME10']);

        // Cancelling gives the use back; a channel-given discount is kept as sent.
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$other['id'].'/cancel', ['reason' => 'Changed mind']);
        self::assertSame(1, array_column($this->call('cs', 'GET', '/api/promotions'), 'times_used', 'code')['WELCOME10']);
        self::assertSame('1.00', $this->order('P-4', [['sku' => 'MUG', 'quantity' => 1]], ['promotion_code' => 'WELCOME10'], 'cara@example.test')['totals']['discount']);
        $given = $this->order('P-5', [['sku' => 'MUG', 'quantity' => 4]], ['discount' => ['amount' => '3.00', 'code' => 'PLATFORM']]);
        self::assertSame(['3.00', 'PLATFORM', '4.95'], [$given['totals']['discount'], $given['totals']['discount_code'], $given['totals']['shipping_gross']], 'no automatic promotions on top of a channel discount');
        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/channels/{$this->channel}/orders", json_encode(['external_order_id' => 'P-6', 'placed_at' => '2026-11-28', 'customer' => ['name' => 'A', 'email' => 'a@example.test'], 'shipping_address' => 'S', 'lines' => [['sku' => 'MUG', 'quantity' => 1]], 'discount' => ['amount' => '1.00'], 'promotion_code' => 'WELCOME10'])));

        // Expired and inactive promotions do not apply.
        $id = array_column($this->call('cs', 'GET', '/api/promotions'), 'id', 'code')['WELCOME10'];
        $this->call('shop', 'PUT', "/api/promotions/$id", ['name' => 'Welcome', 'code' => 'WELCOME10', 'kind' => 'percentage', 'percent' => '10', 'valid_until' => '2020-01-01']);
        $this->order('P-7', [['sku' => 'MUG', 'quantity' => 1]], ['promotion_code' => 'WELCOME10'], 'dan@example.test', 400);
    }
}
