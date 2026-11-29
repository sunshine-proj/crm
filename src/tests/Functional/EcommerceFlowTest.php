<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Service\Ecommerce\OnlineOrderService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, e-commerce: channels and prices, online order import (idempotent), stock reservation that no other stock
 * movement can take, payment, dispatch through the existing sales and inventory flows, cancellation, backorder
 * refusal, safety stock, reservation on payment, expiry of unpaid reservations and delivery confirmation.
 */
final class EcommerceFlowTest extends ApiTestCase
{
    /** @var array{client: int, warehouse: int, product: int, other: int} */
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

        $client = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'Bill-to account of the webshop'], 201)['id'];
        $warehouse = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUP', 'name' => 'Supplier'], 201)['id'];
        $product = $this->call('finance', 'POST', '/api/products', ['sku' => 'MUG-1', 'name' => 'Mug', 'currency' => 'EUR', 'unit_price' => '8.00'], 201)['id'];
        $other = $this->call('finance', 'POST', '/api/products', ['sku' => 'CAP-1', 'name' => 'Cap', 'currency' => 'EUR', 'unit_price' => '12.00'], 201)['id'];
        // 5 mugs in stock; no caps.
        $order = $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $supplier, 'currency' => 'EUR', 'ordered_at' => '2026-11-01', 'items' => [['product_id' => $product, 'quantity' => 5, 'unit_cost' => '3.00']]], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/purchase-orders/$order/receipts", ['warehouse_id' => $warehouse, 'received_at' => '2026-11-02', 'items' => [['product_id' => $product, 'quantity' => 5]]], 201);
        $this->fixture = ['client' => $client, 'warehouse' => $warehouse, 'product' => $product, 'other' => $other];
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    private function channel(array $fields = []): int
    {
        return $this->call('shop', 'POST', '/api/ecommerce/channels', $fields + ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse']], 201)['id'];
    }

    /** @param list<array<string, mixed>> $lines */
    private function import(int $channel, string $externalId, array $lines, array $extra = [], int $expected = 201): array
    {
        return $this->call('cs', 'POST', "/api/ecommerce/channels/$channel/orders", $extra + ['external_order_id' => $externalId, 'placed_at' => '2026-11-28T10:15:00+01:00', 'customer' => ['name' => 'Ann Buyer', 'email' => 'Ann@Example.test'], 'shipping_address' => "Main St 1\n1000 Town", 'lines' => $lines], $expected);
    }

    private function sellable(int $channel): int
    {
        $rows = array_column($this->call('cs', 'GET', "/api/ecommerce/channels/$channel/availability"), 'sellable', 'sku');

        return $rows['MUG-1'];
    }

    public function test_channels_and_prices_are_managed_by_e_commerce_managers(): void
    {
        self::assertSame(403, $this->callAs('user', 'GET', '/api/ecommerce/channels'));
        self::assertSame(403, $this->callAs('cs', 'POST', '/api/ecommerce/channels', '{}'), 'customer service does not configure channels');
        self::assertInvalid($this->callAs('shop', 'POST', '/api/ecommerce/channels', json_encode(['code' => 'web', 'name' => 'Webshop', 'kind' => 'shop', 'currency' => 'EUR', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse']])));
        $channel = $this->channel();
        self::assertSame(['WEB', 'Webshop customers', 'MAIN', false, true], array_values(array_intersect_key($this->call('cs', 'GET', '/api/ecommerce/channels')[0], array_flip(['code', 'client_title', 'warehouse_code', 'allow_backorders', 'active']))));
        self::assertSame(409, $this->callAs('shop', 'POST', '/api/ecommerce/channels', json_encode(['code' => 'WEB', 'name' => 'Again', 'kind' => 'platform', 'currency' => 'EUR', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse']])), 'codes are unique');

        $mug = "/api/ecommerce/channels/$channel/listings/".$this->fixture['product'];
        self::assertSame(403, $this->callAs('cs', 'PUT', $mug, '{"price":"9.90","published":true}'));
        self::assertInvalid($this->callAs('shop', 'PUT', $mug, '{"price":"-1","published":true}'));
        self::assertSame(['9.90', true, 5], array_values(array_intersect_key($this->call('shop', 'PUT', $mug, ['price' => '9.90', 'published' => true]), array_flip(['price', 'published', 'sellable']))));
        $this->call('shop', 'PUT', "/api/ecommerce/channels/$channel/listings/".$this->fixture['other'], ['price' => '15.00', 'published' => false]);
        self::assertCount(2, $this->call('cs', 'GET', "/api/ecommerce/channels/$channel/listings"));
        self::assertSame(['MUG-1'], array_column($this->call('cs', 'GET', "/api/ecommerce/channels/$channel/availability"), 'sku'), 'only published products are offered');
        self::assertSame(404, $this->callAs('shop', 'PUT', "/api/ecommerce/channels/$channel/listings/999", '{"price":"1.00"}'));

        // A client account that bills a channel cannot be deleted.
        self::assertSame(409, $this->callAs('admin', 'DELETE', '/api/clients/'.$this->fixture['client']));
    }

    public function test_orders_import_once_reserve_stock_and_dispatch_through_the_sales_order(): void
    {
        $channel = $this->channel(['allow_backorders' => true]);
        $this->call('shop', 'PUT', "/api/ecommerce/channels/$channel/listings/".$this->fixture['product'], ['price' => '9.90', 'published' => true]);

        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/channels/$channel/orders", json_encode(['external_order_id' => 'X', 'placed_at' => '2026-11-28', 'customer' => ['name' => 'A', 'email' => 'a@example.test'], 'shipping_address' => 'S', 'lines' => [['sku' => 'CAP-1', 'quantity' => 1]]])), 'no published price and none given');
        self::assertInvalid($this->callAs('cs', 'POST', "/api/ecommerce/channels/$channel/orders", json_encode(['external_order_id' => 'X', 'placed_at' => '2026-11-28', 'customer' => ['name' => 'A', 'email' => 'not-an-email'], 'shipping_address' => 'S', 'lines' => [['sku' => 'MUG-1', 'quantity' => 1]]])));

        $order = $this->import($channel, '1001', [['sku' => 'MUG-1', 'quantity' => 3]]);
        self::assertSame(['open', 'pending', 'open', '29.70', 'ann@example.test', false, false], [$order['status'], $order['payment_status'], $order['fulfilment'], $order['total'], $order['customer_email'], $order['waiting_for_stock'], $order['duplicate']]);
        self::assertSame([3, 0, '9.90'], [$order['lines'][0]['reserved'], $order['lines'][0]['waiting'], $order['lines'][0]['unit_price']], 'listing price when the import gives none');
        self::assertSame(['imported', 'reserved'], array_column($order['events'], 'type'));
        self::assertStringStartsWith('SO-', $order['order_number']);
        self::assertSame(2, $this->sellable($channel));

        $again = $this->import($channel, '1001', [['sku' => 'MUG-1', 'quantity' => 30]], [], 200);
        self::assertSame([$order['id'], true, '29.70'], [$again['id'], $again['duplicate'], $again['total']], 'importing the same channel order again returns it unchanged');

        // A second order with a charged price: 2 mugs reserved, 2 short; a cap with no stock is short too.
        $second = $this->import($channel, '1002', [['sku' => 'MUG-1', 'quantity' => 4, 'unit_price' => '8.50'], ['product_id' => $this->fixture['other'], 'quantity' => 1, 'unit_price' => '15.00']], ['payment' => ['reference' => 'psp_abc']]);
        self::assertSame(['49.00', 'paid', true], [$second['total'], $second['payment_status'], $second['waiting_for_stock']]);
        self::assertSame([[2, 2], [0, 1]], array_map(static fn (array $line): array => [$line['reserved'], $line['waiting']], $second['lines']));
        self::assertSame(['imported', 'reserved', 'stock_short', 'paid'], array_column($second['events'], 'type'));
        self::assertSame(0, $this->sellable($channel));

        // A business order cannot dispatch stock reserved for online orders.
        $quote = $this->call('user', 'POST', '/api/quotes', ['client_id' => $this->fixture['client'], 'currency' => 'EUR', 'items' => [['product_id' => $this->fixture['product'], 'quantity' => 1]]], 201)['id'];
        $this->callAs('user', 'PATCH', "/api/quotes/$quote/status", '{"status":"sent"}');
        $this->callAs('user', 'PATCH', "/api/quotes/$quote/status", '{"status":"accepted"}');
        $b2b = $this->call('user', 'POST', "/api/quotes/$quote/convert", [], 201)['id'];
        $b2bShipment = $this->call('user', 'POST', "/api/sales-orders/$b2b/shipments", ['items' => [['product_id' => $this->fixture['product'], 'quantity' => 1]]], 201)['id'];
        self::assertSame(409, $this->callAs('inventory', 'POST', "/api/inventory/sales-shipments/$b2bShipment/dispatch", json_encode(['warehouse_id' => $this->fixture['warehouse']])), $this->lastBody);

        // The online order ships through its sales order; dispatch uses up its reservation.
        $shipment = $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => [['product_id' => $this->fixture['product'], 'quantity' => 3]], 'reference' => 'PKG-1'], 201)['id'];
        self::assertSame(200, $this->callAs('inventory', 'POST', "/api/inventory/sales-shipments/$shipment/dispatch", json_encode(['warehouse_id' => $this->fixture['warehouse']])), $this->lastBody);
        $shipped = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
        self::assertSame(['shipped', 0, 0], [$shipped['fulfilment'], $shipped['lines'][0]['reserved'], $shipped['lines'][0]['waiting']]);
        self::assertSame(['shipped', 'dispatched'], array_slice(array_column($shipped['events'], 'type'), 2, 2));
        self::assertSame(0, $this->sellable($channel), '2 on hand, both held for order 1002');
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/cancel', '{"reason":"Changed mind"}'), 'shipped orders are returned, not cancelled');

        // Payment of the first order; a second payment is refused.
        self::assertInvalid($this->callAs('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/payment', '{}'));
        self::assertSame('paid', $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/payment', ['reference' => 'bank-77', 'paid_at' => '2026-11-28T12:00:00+01:00'])['payment_status']);
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/payment', '{"reference":"again"}'));

        // Cancelling order 1002 releases its stock, which the business order can then take.
        self::assertInvalid($this->callAs('cs', 'POST', '/api/ecommerce/orders/'.$second['id'].'/cancel', '{}'), 'a reason is required');
        $cancelled = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$second['id'].'/cancel', ['reason' => 'Customer asked']);
        self::assertSame(['cancelled', 'cancelled', false, [0, 0]], [$cancelled['status'], $cancelled['fulfilment'], $cancelled['waiting_for_stock'], array_column($cancelled['lines'], 'reserved')]);
        self::assertSame(2, $this->sellable($channel));
        self::assertSame(200, $this->callAs('inventory', 'POST', "/api/inventory/sales-shipments/$b2bShipment/dispatch", json_encode(['warehouse_id' => $this->fixture['warehouse']])), $this->lastBody);
        self::assertSame(409, $this->callAs('user', 'POST', '/api/sales-orders/'.$second['sales_order_id'].'/shipments', json_encode(['items' => [['product_id' => $this->fixture['product'], 'quantity' => 1]]])), 'a cancelled order ships nothing');
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/ecommerce/orders/'.$second['id'].'/allocate'));

        $list = $this->call('cs', 'GET', '/api/ecommerce/orders?status=open');
        self::assertSame(['1001'], array_column($list, 'external_order_id'));
        self::assertCount(2, $this->call('cs', 'GET', "/api/ecommerce/orders?channel_id=$channel"));
        self::assertInvalid($this->callAs('cs', 'GET', '/api/ecommerce/orders?status=lost'));
        self::assertSame(404, $this->callAs('cs', 'GET', '/api/ecommerce/orders/999'));
    }

    public function test_short_orders_reserve_arriving_stock_when_allocated(): void
    {
        $channel = $this->channel(['allow_backorders' => true]);
        $order = $this->import($channel, 'A-1', [['sku' => 'CAP-1', 'quantity' => 2, 'unit_price' => '15.00']]);
        self::assertSame([0, 2, true], [$order['lines'][0]['reserved'], $order['lines'][0]['waiting'], $order['waiting_for_stock']]);

        $supplier = $this->call('user', 'GET', '/api/inventory/suppliers')[0]['id'];
        $po = $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $supplier, 'currency' => 'EUR', 'ordered_at' => '2026-11-03', 'items' => [['product_id' => $this->fixture['other'], 'quantity' => 1, 'unit_cost' => '4.00']]], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/purchase-orders/$po/receipts", ['warehouse_id' => $this->fixture['warehouse'], 'received_at' => '2026-11-04', 'items' => [['product_id' => $this->fixture['other'], 'quantity' => 1]]], 201);
        $allocated = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/allocate');
        self::assertSame([1, 1], [$allocated['lines'][0]['reserved'], $allocated['lines'][0]['waiting']]);
        $again = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/allocate');
        self::assertSame([1, 1], [$again['lines'][0]['reserved'], $again['lines'][0]['waiting']], 'nothing is reserved twice');

        // An inactive channel imports nothing; switching the module off closes the API but keeps the orders.
        $this->call('shop', 'PUT', "/api/ecommerce/channels/$channel", ['code' => 'WEB', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse'], 'active' => false]);
        self::assertSame(409, $this->callAs('cs', 'POST', "/api/ecommerce/channels/$channel/orders", json_encode(['external_order_id' => 'A-2'])));
        self::assertInvalid($this->callAs('shop', 'PUT', "/api/ecommerce/channels/$channel", json_encode(['code' => 'WEB', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'GBP', 'client_id' => 999, 'warehouse_id' => $this->fixture['warehouse']])));
        self::assertSame(409, $this->callAs('shop', 'PUT', "/api/ecommerce/channels/$channel", json_encode(['code' => 'WEB', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'GBP', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse']])), 'the currency is fixed once orders exist');
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', '{"enabled":false}'));
        self::assertSame(404, $this->callAs('cs', 'GET', '/api/ecommerce/orders'));
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', '{"enabled":true}'));
        self::assertCount(1, $this->call('cs', 'GET', '/api/ecommerce/orders'));
    }

    public function test_the_e_commerce_profile_adds_its_dashboard_figures(): void
    {
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/business-profiles/ecommerce', '{"active":true}'), $this->lastBody);
        $channel = $this->channel();
        $this->import($channel, 'D-1', [['sku' => 'MUG-1', 'quantity' => 1, 'unit_price' => '9.90']]);
        $this->import($channel, 'D-2', [['sku' => 'MUG-1', 'quantity' => 1, 'unit_price' => '9.90']], ['payment' => ['reference' => 'psp_1']]);
        self::assertSame(200, $this->callAs('cs', 'GET', '/api/dashboard/summary'));
        self::assertSame(['online_orders_awaiting_payment' => 1, 'online_orders_to_ship' => 1], array_column($this->json()['metrics'], 'value', 'key'));
        self::assertSame(200, $this->callAs('user', 'GET', '/api/dashboard/summary'));
        self::assertSame(['online_orders_awaiting_payment' => 1, 'online_orders_to_ship' => 1], array_column($this->json()['metrics'], 'value', 'key'), 'the module is not restricted, so everyone sees the figures');
    }

    public function test_a_channel_without_backorders_refuses_orders_it_cannot_cover(): void
    {
        $channel = $this->channel();
        $this->import($channel, 'B-1', [['sku' => 'MUG-1', 'quantity' => 6, 'unit_price' => '9.90']], [], 409);
        self::assertStringContainsString('does not accept backorders', $this->json()['error']);
        self::assertStringContainsString('1 × MUG-1', $this->json()['error']);
        self::assertSame([], $this->call('cs', 'GET', '/api/ecommerce/orders'), 'the refused order is not stored');
        $this->call('shop', 'PUT', "/api/ecommerce/channels/$channel/listings/".$this->fixture['product'], ['price' => '9.90', 'published' => true]);
        self::assertSame(5, $this->sellable($channel), 'nothing was reserved');

        $order = $this->import($channel, 'B-1', [['sku' => 'MUG-1', 'quantity' => 5, 'unit_price' => '9.90']]);
        self::assertSame([5, false], [$order['lines'][0]['reserved'], $order['waiting_for_stock']]);
        $this->import($channel, 'B-2', [['sku' => 'MUG-1', 'quantity' => 1, 'unit_price' => '9.90']], [], 409);
    }

    public function test_safety_stock_is_kept_back_from_what_the_channel_may_sell(): void
    {
        $channel = $this->channel();
        $mug = "/api/ecommerce/channels/$channel/listings/".$this->fixture['product'];
        self::assertInvalid($this->callAs('shop', 'PUT', $mug, '{"price":"9.90","published":true,"safety_stock":-1}'));
        self::assertInvalid($this->callAs('shop', 'PUT', $mug, '{"price":"9.90","published":true,"safety_stock":"2"}'));
        self::assertSame([2, 3], array_values(array_intersect_key($this->call('shop', 'PUT', $mug, ['price' => '9.90', 'published' => true, 'safety_stock' => 2]), array_flip(['safety_stock', 'sellable']))));

        // An order that has been placed may still use the safety stock.
        $order = $this->import($channel, 'S-1', [['sku' => 'MUG-1', 'quantity' => 4]]);
        self::assertSame(4, $order['lines'][0]['reserved']);
        self::assertSame(0, $this->sellable($channel), 'never below zero');
        self::assertSame(0, $this->call('shop', 'PUT', $mug, ['price' => '9.90', 'published' => true])['safety_stock'], 'leaving it out sets none');
        self::assertSame(1, $this->sellable($channel));
    }

    public function test_adjustments_transfers_and_supplier_returns_leave_reserved_stock_alone(): void
    {
        $channel = $this->channel();
        $this->import($channel, 'R-1', [['sku' => 'MUG-1', 'quantity' => 3, 'unit_price' => '9.90']]);
        $product = $this->fixture['product'];
        $warehouse = $this->fixture['warehouse'];

        self::assertSame(409, $this->callAs('admin', 'POST', '/api/inventory/adjustments', json_encode(['product_id' => $product, 'warehouse_id' => $warehouse, 'quantity_delta' => -3, 'reason' => 'Breakage'])));
        self::assertStringContainsString('only 2 can be taken', $this->json()['error']);
        $this->call('admin', 'POST', '/api/inventory/adjustments', ['product_id' => $product, 'warehouse_id' => $warehouse, 'quantity_delta' => -1, 'reason' => 'Breakage'], 201);

        $store = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'STORE', 'name' => 'Store'], 201)['id'];
        $transfer = ['product_id' => $product, 'from_warehouse_id' => $warehouse, 'to_warehouse_id' => $store, 'moved_on' => '2026-11-29'];
        self::assertSame(409, $this->callAs('inventory', 'POST', '/api/inventory/transfers', json_encode($transfer + ['quantity' => 2])), $this->lastBody);
        $this->call('inventory', 'POST', '/api/inventory/transfers', $transfer + ['quantity' => 1], 201);

        // 3 on hand, all 3 reserved: the supplier cannot take any back.
        $po = $this->call('user', 'GET', '/api/inventory/purchase-orders')[0]['id'];
        self::assertSame(409, $this->callAs('inventory', 'POST', '/api/inventory/returns', json_encode(['return_type' => 'supplier', 'source_type' => 'purchase_order', 'source_id' => $po, 'warehouse_id' => $warehouse, 'returned_at' => '2026-11-29', 'items' => [['product_id' => $product, 'quantity' => 1]]])), $this->lastBody);
        self::assertStringContainsString('reserved for online orders', $this->json()['error']);

        // Stock movements in, and switching the module off (reservations no longer count), are unaffected.
        $this->call('admin', 'POST', '/api/inventory/adjustments', ['product_id' => $product, 'warehouse_id' => $warehouse, 'quantity_delta' => 2, 'reason' => 'Found'], 201);
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', '{"enabled":false}'));
        $this->call('admin', 'POST', '/api/inventory/adjustments', ['product_id' => $product, 'warehouse_id' => $warehouse, 'quantity_delta' => -5, 'reason' => 'Stocktake'], 201);
    }

    public function test_stock_can_be_reserved_on_payment_and_unpaid_reservations_expire(): void
    {
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['reserve_on_payment' => true]])), $this->lastBody);
        $channel = $this->channel();
        $this->call('shop', 'PUT', "/api/ecommerce/channels/$channel/listings/".$this->fixture['product'], ['price' => '9.90', 'published' => true]);

        $order = $this->import($channel, 'P-1', [['sku' => 'MUG-1', 'quantity' => 2]]);
        self::assertSame([0, 2, true, true], [$order['lines'][0]['reserved'], $order['lines'][0]['waiting'], $order['waiting_for_stock'], $order['stock_on_payment']]);
        self::assertSame(['imported', 'awaiting_payment'], array_column($order['events'], 'type'));
        self::assertSame(5, $this->sellable($channel), 'nothing is held before payment');
        // Paid in the import: held at once.
        $paidAtImport = $this->import($channel, 'P-2', [['sku' => 'MUG-1', 'quantity' => 1]], ['payment' => ['reference' => 'psp_2']]);
        self::assertSame([1, ['imported', 'reserved', 'paid']], [$paidAtImport['lines'][0]['reserved'], array_column($paidAtImport['events'], 'type')]);
        // A channel without backorders still refuses what its stock cannot cover.
        $this->import($channel, 'P-3', [['sku' => 'MUG-1', 'quantity' => 5]], [], 409);

        $paid = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/payment', ['reference' => 'bank-1']);
        self::assertSame([2, false, false], [$paid['lines'][0]['reserved'], $paid['waiting_for_stock'], $paid['stock_on_payment']]);
        self::assertSame(['imported', 'awaiting_payment', 'paid', 'reserved'], array_column($paid['events'], 'type'));
        self::assertSame(2, $this->sellable($channel));

        // Reserved on import, released when unpaid for longer than the limit; paid orders keep theirs.
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['reserve_on_payment' => false, 'unpaid_reservation_hours' => 24]])), $this->lastBody);
        self::assertSame(400, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['unpaid_reservation_hours' => 721]])));
        $unpaid = $this->import($channel, 'P-4', [['sku' => 'MUG-1', 'quantity' => 2]]);
        self::assertSame([2, false], [$unpaid['lines'][0]['reserved'], $unpaid['stock_on_payment']]);
        $service = static::getContainer()->get(OnlineOrderService::class);
        self::assertSame(0, $service->expireUnpaidReservations(new \DateTimeImmutable('+23 hours')));
        self::assertSame(1, $service->expireUnpaidReservations(new \DateTimeImmutable('+25 hours')));
        self::assertSame(0, $service->expireUnpaidReservations(new \DateTimeImmutable('+25 hours')), 'safe to run again');
        $lapsed = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$unpaid['id']);
        self::assertSame([0, 2, true], [$lapsed['lines'][0]['reserved'], $lapsed['lines'][0]['waiting'], $lapsed['stock_on_payment']]);
        self::assertSame('reservation_expired', array_column($lapsed['events'], 'type')[2]);
        self::assertStringContainsString('2 × MUG-1', $lapsed['events'][2]['message']);
        self::assertSame(2, $this->sellable($channel), '5 less the 3 held for the two paid orders');

        // Customer service may hold it again by hand; with no limit, nothing expires; paying keeps the stock held.
        self::assertSame([2, 0], array_values(array_intersect_key($this->call('cs', 'POST', '/api/ecommerce/orders/'.$unpaid['id'].'/allocate')['lines'][0], array_flip(['reserved', 'waiting']))));
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['unpaid_reservation_hours' => 0]])));
        self::assertSame(0, $service->expireUnpaidReservations(new \DateTimeImmutable('+1000 hours')));
        $settled = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$unpaid['id'].'/payment', ['reference' => 'bank-4']);
        self::assertSame([2, false], [$settled['lines'][0]['reserved'], $settled['stock_on_payment']]);
        self::assertSame('paid', array_column($settled['events'], 'type')[count($settled['events']) - 1], 'nothing left to reserve after payment');
        self::assertSame(0, $this->sellable($channel));
    }

    public function test_delivery_is_confirmed_once_the_order_has_shipped(): void
    {
        $channel = $this->channel();
        $order = $this->import($channel, 'D-1', [['sku' => 'MUG-1', 'quantity' => 2, 'unit_price' => '9.90']], ['payment' => ['reference' => 'psp_1']]);
        self::assertNull($order['delivered_at']);
        $delivered = '/api/ecommerce/orders/'.$order['id'].'/delivered';
        self::assertSame(409, $this->callAs('cs', 'POST', $delivered, '{}'), 'nothing has shipped');
        $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => [['product_id' => $this->fixture['product'], 'quantity' => 1]]], 201);
        self::assertSame(409, $this->callAs('cs', 'POST', $delivered, '{}'), 'only part has shipped');
        $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => [['product_id' => $this->fixture['product'], 'quantity' => 1]]], 201);
        self::assertInvalid($this->callAs('cs', 'POST', $delivered, '{"delivered_at":"2026-11-01T10:00:00+01:00"}'), 'before the order was placed');
        self::assertInvalid($this->callAs('cs', 'POST', $delivered, '{"delivered_at":"soon"}'));
        $done = $this->call('cs', 'POST', $delivered, ['delivered_at' => '2026-11-29T09:30:00+01:00']);
        self::assertStringStartsWith('2026-11-29T', $done['delivered_at']);
        self::assertSame('delivered', array_column($done['events'], 'type')[count($done['events']) - 1]);
        self::assertSame(409, $this->callAs('cs', 'POST', $delivered, '{}'), 'confirmed once');
        self::assertSame(403, $this->callAs('user', 'POST', $delivered, '{}'));
    }

    public function test_order_number_prefix_and_no_personal_data_in_the_audit_log(): void
    {
        self::assertInvalid($this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['order_number_prefix' => 'web shop']])));
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['order_number_prefix' => 'WEB', 'default_channel' => 1]])), $this->lastBody);
        $channel = $this->channel(['allow_backorders' => true]);
        $order = $this->import($channel, 'N-1', [['sku' => 'MUG-1', 'quantity' => 1, 'unit_price' => '9.90']]);
        self::assertStringStartsWith('WEB-'.date('Y').'-', $order['order_number']);
        $entries = json_encode($this->auditRecords());
        self::assertStringContainsString('Online order imported.', $entries);
        self::assertStringNotContainsString('ann@example.test', strtolower($entries), 'who ordered stays out of the audit log');
        self::assertStringNotContainsString('Main St', $entries);
    }
}
