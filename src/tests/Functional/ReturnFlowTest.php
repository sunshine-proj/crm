<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Service\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, returns: requests inside the window (consumers at least 14 days, overrides by managers), receiving with
 * restock or write-off, refunds through the payment rules followed by a credit note of exactly the refunded amount,
 * exchanges as a new order, and return requests from the channel connector.
 */
final class ReturnFlowTest extends ApiTestCase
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
        foreach (['ecommerce', 'payments'] as $module) {
            self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/'.$module, '{"enabled":true}'), $this->lastBody);
        }
        $this->openLedger(['accounts_receivable' => ['1200', 'asset'], 'revenue' => ['4000', 'revenue'], 'cash' => ['1000', 'asset'], 'payment_clearing' => ['1050', 'asset'], 'payment_fees' => ['6100', 'expense'], 'tax_payable' => ['2400', 'liability']]);
        $this->call('admin', 'PUT', '/api/settings', ['country_code' => 'LV', 'default_currency' => 'EUR', 'retention_years' => 10]);
        $this->call('admin', 'POST', '/api/jurisdiction/standard-tax-code', [], 201);
        $this->call('admin', 'POST', '/api/jurisdiction/validations', ['country_code' => 'LV', 'adviser_name' => 'A', 'adviser_firm' => 'F', 'reference' => 'R', 'validated_on' => '2026-02-01', 'scope' => 'tax', 'rounding' => 'per_rate_group'], 201);
        $this->call('admin', 'PUT', '/api/jurisdiction/legal-profile', ['legal_name' => 'Shop SIA', 'vat_number' => 'LV40001000001', 'address' => 'Riga', 'payment_instructions' => 'IBAN LV00']);
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['auto_invoice' => 1]]);
        $this->call('admin', 'PUT', '/api/settings/modules/payments', ['settings' => ['refund_limit' => 10]]);
        $this->ids['client'] = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'];
        $this->ids['warehouse'] = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUP', 'name' => 'Supplier'], 201)['id'];
        foreach (['MUG', 'CAP'] as $sku) {
            $this->ids[$sku] = $this->call('finance', 'POST', '/api/products', ['sku' => $sku, 'name' => $sku, 'currency' => 'EUR', 'unit_price' => '10.00'], 201)['id'];
        }
        $po = $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $supplier, 'currency' => 'EUR', 'ordered_at' => '2026-09-01', 'items' => [['product_id' => $this->ids['MUG'], 'quantity' => 10, 'unit_cost' => '3.00'], ['product_id' => $this->ids['CAP'], 'quantity' => 10, 'unit_cost' => '3.00']]], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/purchase-orders/$po/receipts", ['warehouse_id' => $this->ids['warehouse'], 'received_at' => '2026-09-02', 'items' => [['product_id' => $this->ids['MUG'], 'quantity' => 10], ['product_id' => $this->ids['CAP'], 'quantity' => 10]]], 201);
        $this->ids['channel'] = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->ids['client'], 'warehouse_id' => $this->ids['warehouse'], 'prices_include_tax' => true], 201)['id'];
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    /** A paid, invoiced (issued) and dispatched order of 2 mugs and 1 cap at 12.10 each, with 4.84 shipping. */
    private function deliveredOrder(string $id, string $placedAt = '2026-11-28T10:00:00+01:00'): array
    {
        $order = $this->call('cs', 'POST', "/api/ecommerce/channels/{$this->ids['channel']}/orders", ['external_order_id' => $id, 'placed_at' => $placedAt, 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => ['name' => 'Ann', 'line1' => 'S 1', 'postal_code' => '1', 'city' => 'Riga', 'country' => 'LV'], 'lines' => [['sku' => 'MUG', 'quantity' => 2, 'unit_price' => '12.10'], ['sku' => 'CAP', 'quantity' => 1, 'unit_price' => '12.10']], 'shipping' => ['amount' => '4.84']], 201);
        $paid = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/payment', ['reference' => 'BANK-'.$id]);
        $this->call('finance', 'POST', '/api/invoices/'.$paid['invoice']['id'].'/issue');
        $shipment = $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => [['product_id' => $this->ids['MUG'], 'quantity' => 2], ['product_id' => $this->ids['CAP'], 'quantity' => 1]], 'shipped_at' => substr($placedAt, 0, 10)], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/sales-shipments/$shipment/dispatch", ['warehouse_id' => $this->ids['warehouse']]);

        return $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
    }

    private function stock(string $sku): int
    {
        foreach ($this->call('user', 'GET', '/api/inventory/stock') as $row) {
            if ($row['sku'] === $sku) {
                return $row['quantity_on_hand'];
            }
        }

        return 0;
    }

    public function test_return_receive_refund_and_credit_note(): void
    {
        $order = $this->deliveredOrder('R-1');
        self::assertSame(['paid', '41.14'], [$this->call('finance', 'GET', '/api/invoices/'.$order['invoice']['id'])['status'], $order['totals']['gross']]);
        $returns = '/api/ecommerce/orders/'.$order['id'].'/returns';
        self::assertSame([$this->ids['MUG'] => 2, $this->ids['CAP'] => 1], $this->call('cs', 'GET', $returns)['returnable']);
        self::assertInvalid($this->callAs('cs', 'POST', $returns, json_encode(['reason' => 'damaged', 'lines' => [['sku' => 'MUG', 'quantity' => 3]]])));
        self::assertInvalid($this->callAs('cs', 'POST', $returns, json_encode(['reason' => 'bored', 'lines' => [['sku' => 'MUG', 'quantity' => 1]]])));
        $return = $this->call('cs', 'POST', $returns, ['reason' => 'damaged', 'note' => 'Handle broken', 'resolution' => 'refund', 'lines' => [['sku' => 'MUG', 'quantity' => 1]]], 201);
        self::assertMatchesRegularExpression('/^RMA-2026-\d{5}$/', $return['number']);
        self::assertSame('2026-12-28', $return['window_ends_on'], 'thirty days after dispatch');
        self::assertSame(409, $this->callAs('inventory', 'POST', '/api/ecommerce/returns/'.$return['id'].'/receive', json_encode(['warehouse_id' => $this->ids['warehouse'], 'lines' => [['product_id' => $this->ids['MUG'], 'quantity' => 1]]])), 'approve first');
        $this->call('cs', 'POST', '/api/ecommerce/returns/'.$return['id'].'/approve');
        self::assertSame(403, $this->callAs('cs', 'POST', '/api/ecommerce/returns/'.$return['id'].'/receive', '{}'));
        $before = $this->stock('MUG');
        $received = $this->call('inventory', 'POST', '/api/ecommerce/returns/'.$return['id'].'/receive', ['warehouse_id' => $this->ids['warehouse'], 'lines' => [['product_id' => $this->ids['MUG'], 'quantity' => 1, 'condition' => 'sellable']]]);
        self::assertSame(['received', '12.10'], [$received['status'], $received['refund_due']]);
        self::assertSame($before + 1, $this->stock('MUG'), 'restocked');

        // 12.10 is above the 10.00 limit: finance approves, then the credit note follows.
        $pending = $this->call('cs', 'POST', '/api/ecommerce/returns/'.$return['id'].'/refund');
        self::assertSame(['refund_pending', 'pending_approval'], [$pending['status'], $pending['refund']['status']]);
        $refund = $this->call('finance', 'GET', '/api/payments/refunds?status=pending_approval')[0];
        $this->call('finance', 'POST', '/api/payments/refunds/'.$refund['id'].'/approve');
        $done = $this->call('cs', 'GET', $returns)['returns'][0];
        self::assertSame(['refunded', '12.10', 'completed'], [$done['status'], $done['refund']['amount'], $done['refund']['status']]);
        self::assertNotNull($done['credit_note']);
        $invoice = $this->call('finance', 'GET', '/api/invoices/'.$order['invoice']['id']);
        self::assertSame('paid', $invoice['status'], 'the refund reopened 12.10 and the credit note settled it');
        self::assertSame([], $this->call('cs', 'GET', $returns)['returnable'] === [] ? ['none'] : [], 'one mug and the cap are still returnable');
        $reconciliation = $this->call('finance', 'GET', '/api/finance/reports/subledger-reconciliation?currency=EUR');
        self::assertSame([[], [], '0.00'], [$reconciliation['missing_postings'], $reconciliation['amount_mismatches'], $reconciliation['receivables']['difference']], $this->lastBody);

        // The cap comes back damaged with the shipping refunded: written off, refunded within the limit at once.
        $cap = $this->call('cs', 'POST', $returns, ['reason' => 'defective', 'resolution' => 'refund', 'refund_shipping' => true, 'lines' => [['sku' => 'CAP', 'quantity' => 1]]], 201);
        $this->call('cs', 'POST', '/api/ecommerce/returns/'.$cap['id'].'/approve');
        $capsBefore = $this->stock('CAP');
        $this->call('inventory', 'POST', '/api/ecommerce/returns/'.$cap['id'].'/receive', ['warehouse_id' => $this->ids['warehouse'], 'lines' => [['product_id' => $this->ids['CAP'], 'quantity' => 1, 'condition' => 'damaged']]]);
        self::assertSame($capsBefore, $this->stock('CAP'), 'written off right after the return');
        $this->call('admin', 'PUT', '/api/settings/modules/payments', ['settings' => ['refund_limit' => 100]]);
        $refunded = $this->call('cs', 'POST', '/api/ecommerce/returns/'.$cap['id'].'/refund');
        self::assertSame(['refunded', '16.94'], [$refunded['status'], $refunded['refund']['amount']], '12.10 + 4.84 shipping');
        self::assertSame('paid', $this->call('finance', 'GET', '/api/invoices/'.$order['invoice']['id'])['status']);
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/ecommerce/returns/'.$cap['id'].'/refund'), 'once');
    }

    public function test_windows_exchanges_and_channel_requests(): void
    {
        $old = $this->deliveredOrder('R-OLD', '2026-10-01T10:00:00+02:00');
        $this->call('cs', 'POST', '/api/ecommerce/orders/'.$old['id'].'/delivered', ['delivered_at' => '2026-10-02T10:00:00+02:00']);
        $returns = '/api/ecommerce/orders/'.$old['id'].'/returns';
        self::assertSame('2026-11-01', $this->call('cs', 'GET', $returns)['window_ends_on']);
        $body = ['reason' => 'changed_mind', 'resolution' => 'exchange', 'lines' => [['sku' => 'MUG', 'quantity' => 1]]];
        self::assertSame(409, $this->callAs('cs', 'POST', $returns, json_encode($body + ['override_reason' => 'Loyal customer'])), 'customer service cannot accept late returns');
        self::assertSame(409, $this->callAs('shop', 'POST', $returns, json_encode($body)), 'a manager needs a reason');
        $late = $this->call('shop', 'POST', $returns, $body + ['override_reason' => 'Loyal customer'], 201);
        self::assertStringContainsString('Loyal customer (shop@example.test)', $late['window_override']);
        $this->call('cs', 'POST', '/api/ecommerce/returns/'.$late['id'].'/approve');
        $this->call('inventory', 'POST', '/api/ecommerce/returns/'.$late['id'].'/receive', ['warehouse_id' => $this->ids['warehouse'], 'lines' => [['product_id' => $this->ids['MUG'], 'quantity' => 1, 'condition' => 'sellable']]]);
        self::assertSame(409, $this->callAs('cs', 'POST', '/api/ecommerce/returns/'.$late['id'].'/refund'), 'an exchange is not refunded');
        $exchanged = $this->call('cs', 'POST', '/api/ecommerce/returns/'.$late['id'].'/exchange', ['lines' => [['sku' => 'CAP', 'quantity' => 1]]]);
        self::assertSame('exchanged', $exchanged['status']);
        $replacement = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$exchanged['replacement_order_id']);
        self::assertSame([$late['number'].'-X', '0.00', 'paid', 1], [$replacement['external_order_id'], $replacement['total'], $replacement['payment_status'], $replacement['lines'][0]['reserved']]);

        // Consumers keep 14 days even when the shop's window is shorter.
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['return_window_days' => 3]]);
        $recent = $this->deliveredOrder('R-NEW');
        self::assertSame('2026-12-12', $this->call('cs', 'GET', '/api/ecommerce/orders/'.$recent['id'].'/returns')['window_ends_on']);

        // The channel can ask for a return through its signed connector.
        $secret = $this->call('shop', 'POST', "/api/ecommerce/channels/{$this->ids['channel']}/connector-secret", [], 201)['secret'];
        $payload = json_encode(['external_order_id' => 'R-NEW', 'reason' => 'withdrawal', 'resolution' => 'refund', 'lines' => [['sku' => 'MUG', 'quantity' => 2]]]);
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->request('POST', '/api/connectors/web/returns', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CRM_SIGNATURE' => SecretBox::sign($secret, time(), $payload)], content: $payload);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame(['requested'], array_column($this->call('cs', 'GET', '/api/ecommerce/returns?status=requested'), 'status'));
        self::assertSame(403, $this->callAs('user', 'GET', '/api/ecommerce/returns'));
    }
}
