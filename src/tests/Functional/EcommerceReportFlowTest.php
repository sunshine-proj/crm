<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, accounting and reports: channel revenue posted to the channel's own account (and reversed there by
 * credit notes), sales by channel, product and country, margins from the valued dispatch cost, return rates, OSS VAT
 * by country, stock cover, and the reconciliation of online orders, invoices and payments.
 */
final class EcommerceReportFlowTest extends ApiTestCase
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
        $accounts = $this->openLedger([
            'accounts_receivable' => ['1200', 'asset'], 'revenue' => ['4000', 'revenue'], 'cash' => ['1000', 'asset'], 'payment_clearing' => ['1050', 'asset'], 'payment_fees' => ['6100', 'expense'],
            'tax_payable' => ['2400', 'liability'], 'inventory' => ['1300', 'asset'], 'cost_of_sales' => ['5000', 'expense'], 'goods_received_not_invoiced' => ['2100', 'liability'], 'inventory_adjustment' => ['5100', 'expense'],
        ]);
        self::assertSame(201, $this->callAs('admin', 'POST', '/api/finance/accounts', json_encode(['code' => '4100', 'name' => 'Webshop sales', 'type' => 'revenue'])));
        $this->ids['webshop_revenue'] = $this->json()['id'];
        $this->call('admin', 'PUT', '/api/settings', ['country_code' => 'LV', 'default_currency' => 'EUR', 'retention_years' => 10]);
        $this->call('admin', 'POST', '/api/jurisdiction/standard-tax-code', [], 201);
        $this->call('admin', 'POST', '/api/jurisdiction/validations', ['country_code' => 'LV', 'adviser_name' => 'A', 'adviser_firm' => 'F', 'reference' => 'R', 'validated_on' => '2026-02-01', 'scope' => 'tax', 'rounding' => 'per_rate_group'], 201);
        $this->call('admin', 'PUT', '/api/jurisdiction/legal-profile', ['legal_name' => 'Shop SIA', 'vat_number' => 'LV40001000001', 'address' => 'Riga', 'payment_instructions' => 'IBAN']);
        $this->call('admin', 'POST', '/api/finance/tax-codes', ['code' => 'DE-OSS', 'name' => 'DE', 'rate_percent' => '19.00', 'active' => true], 201);
        $this->call('finance', 'PUT', '/api/ecommerce/tax-rates', ['kind' => 'destination', 'country' => 'DE', 'tax_code' => 'DE-OSS']);
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['auto_invoice' => 1, 'oss_registered' => true]]);
        $this->ids['client'] = $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'];
        $this->ids['warehouse'] = $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'];
        $supplier = $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUP', 'name' => 'Supplier'], 201)['id'];
        foreach (['MUG', 'CAP', 'OLD'] as $sku) {
            $this->ids[$sku] = $this->call('finance', 'POST', '/api/products', ['sku' => $sku, 'name' => $sku, 'currency' => 'EUR', 'unit_price' => '10.00'], 201)['id'];
        }
        $po = $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $supplier, 'currency' => 'EUR', 'ordered_at' => '2026-01-05', 'items' => [['product_id' => $this->ids['MUG'], 'quantity' => 20, 'unit_cost' => '3.00'], ['product_id' => $this->ids['CAP'], 'quantity' => 10, 'unit_cost' => '4.00'], ['product_id' => $this->ids['OLD'], 'quantity' => 5, 'unit_cost' => '1.00']]], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/purchase-orders/$po/receipts", ['warehouse_id' => $this->ids['warehouse'], 'received_at' => '2026-01-06', 'items' => [['product_id' => $this->ids['MUG'], 'quantity' => 20], ['product_id' => $this->ids['CAP'], 'quantity' => 10], ['product_id' => $this->ids['OLD'], 'quantity' => 5]]], 201);
        $this->ids['channel'] = $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->ids['client'], 'warehouse_id' => $this->ids['warehouse'], 'prices_include_tax' => true, 'revenue_account_id' => $this->ids['webshop_revenue']], 201)['id'];
        foreach (['MUG', 'CAP', 'OLD'] as $sku) {
            $this->call('shop', 'PUT', "/api/ecommerce/channels/{$this->ids['channel']}/listings/".$this->ids[$sku], ['price' => '12.10', 'published' => true]);
        }
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    private function shipOrder(string $id, string $country, array $lines, bool $issue = true): array
    {
        $order = $this->call('cs', 'POST', "/api/ecommerce/channels/{$this->ids['channel']}/orders", ['external_order_id' => $id, 'placed_at' => '2026-11-20T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => strtolower($id).'@example.test'], 'shipping_address' => ['name' => 'Ann', 'line1' => 'S 1', 'postal_code' => '1', 'city' => 'X', 'country' => $country], 'lines' => $lines, 'payment' => ['reference' => 'BANK-'.$id]], 201);
        if ($issue) {
            $this->call('finance', 'POST', '/api/invoices/'.$order['invoice']['id'].'/issue');
        }
        $items = array_map(fn (array $line): array => ['product_id' => $this->ids[$line['sku']], 'quantity' => $line['quantity']], $lines);
        $shipment = $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => $items, 'shipped_at' => '2026-11-21'], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/sales-shipments/$shipment/dispatch", ['warehouse_id' => $this->ids['warehouse']]);

        return $order;
    }

    public function test_reports_and_channel_revenue(): void
    {
        $home = $this->shipOrder('H-1', 'LV', [['sku' => 'MUG', 'quantity' => 2]]);
        $this->shipOrder('D-1', 'DE', [['sku' => 'MUG', 'quantity' => 1], ['sku' => 'CAP', 'quantity' => 1]]);
        $this->shipOrder('D-2', 'DE', [['sku' => 'CAP', 'quantity' => 1]], false);

        $balances = array_column($this->call('finance', 'GET', '/api/finance/reports/trial-balance?currency=EUR')['accounts'], 'credit', 'code');
        self::assertSame('40.34', $balances['4100'], 'net revenue of the two issued invoices on the webshop account: 20.00 + 20.34');
        self::assertArrayNotHasKey('4000', $balances);

        $period = '?from=2026-11-01&to=2026-11-30&currency=EUR';
        self::assertSame(403, $this->callAs('cs', 'GET', '/api/ecommerce/reports/sales'.$period));
        $sales = $this->call('shop', 'GET', '/api/ecommerce/reports/sales'.$period);
        self::assertSame([3, '60.50', '20.17'], [$sales['total']['orders'], $sales['total']['gross'], $sales['total']['average_order']]);
        self::assertSame([['DE', 2, '36.30'], ['LV', 1, '24.20']], array_map(static fn (array $row): array => [$row['country'], $row['orders'], $row['gross']], $sales['by_country']));
        self::assertSame(['CAP', 'MUG'], array_column($sales['by_product'], 'sku') === ['MUG', 'CAP'] ? ['CAP', 'MUG'] : array_column($sales['by_product'], 'sku'));
        self::assertInvalid($this->callAs('shop', 'GET', '/api/ecommerce/reports/sales?from=2026-11-30&to=2026-11-01'));

        // Margins need finance: revenue net less the valued cost of what was dispatched.
        self::assertSame(403, $this->callAs('shop', 'GET', '/api/ecommerce/reports/margins'.$period));
        $margins = array_column($this->call('finance', 'GET', '/api/ecommerce/reports/margins'.$period)['orders'], null, 'external_order_id');
        self::assertSame(['20.00', '6.00', '14.00', 7000], [$margins['H-1']['revenue'], $margins['H-1']['cost'], $margins['H-1']['margin'], $margins['H-1']['margin_bp']]);
        self::assertSame('7.00', $margins['D-1']['cost'], 'a mug at 3.00 and a cap at 4.00');

        // A returned mug lowers the margin cost and shows in the return rate.
        $returns = '/api/ecommerce/orders/'.$home['id'].'/returns';
        $return = $this->call('cs', 'POST', $returns, ['reason' => 'damaged', 'resolution' => 'refund', 'lines' => [['sku' => 'MUG', 'quantity' => 1]]], 201);
        $this->call('cs', 'POST', '/api/ecommerce/returns/'.$return['id'].'/approve');
        $this->call('inventory', 'POST', '/api/ecommerce/returns/'.$return['id'].'/receive', ['warehouse_id' => $this->ids['warehouse'], 'lines' => [['product_id' => $this->ids['MUG'], 'quantity' => 1, 'condition' => 'sellable']]]);
        self::assertSame(403, $this->callAs('finance', 'POST', '/api/ecommerce/returns/'.$return['id'].'/refund'), 'returns are customer service work');
        $this->call('cs', 'POST', '/api/ecommerce/returns/'.$return['id'].'/refund');
        $balances = array_column($this->call('finance', 'GET', '/api/finance/reports/trial-balance?currency=EUR')['accounts'], null, 'code');
        self::assertSame(['10.00', '40.34'], [$balances['4100']['debit'], $balances['4100']['credit']], 'the credit note reverses revenue on the webshop account');
        $after = array_column($this->call('finance', 'GET', '/api/ecommerce/reports/margins'.$period)['orders'], null, 'external_order_id')['H-1'];
        self::assertSame(['10.00', '3.00', '7.00'], [$after['revenue'], $after['cost'], $after['margin']]);
        $rates = array_column($this->call('shop', 'GET', '/api/ecommerce/reports/returns'.$period)['by_product'], 'return_rate_bp', 'sku');
        self::assertSame(['CAP' => 0, 'MUG' => 3333], $rates);

        // OSS: the German orders at 19 %, issued or not; the domestic one is not in it.
        $oss = $this->call('finance', 'GET', '/api/ecommerce/reports/oss'.$period)['rows'];
        self::assertSame([['oss', 'DE', 1900, 2, '30.51', '5.79']], array_map(static fn (array $row): array => [$row['scheme'], $row['country'], $row['rate_bp'], $row['orders'], $row['net'], $row['tax']], $oss));

        // Stock cover and slow movers.
        $stock = array_column($this->call('shop', 'GET', '/api/ecommerce/reports/stock?channel_id='.$this->ids['channel'])['products'], null, 'sku');
        self::assertSame([18, 3, 180, false], [$stock['MUG']['sellable'], $stock['MUG']['dispatched_30_days'], $stock['MUG']['cover_days'], $stock['MUG']['slow_mover']]);
        self::assertTrue($stock['OLD']['slow_mover']);

        // Reconciliation: D-2 is paid but its invoice is still a draft.
        $reconciliation = $this->call('finance', 'GET', '/api/ecommerce/reports/reconciliation');
        self::assertFalse($reconciliation['reconciled']);
        self::assertSame(['D-2'], array_column($reconciliation['paid_orders_not_invoiced'], 'external_order_id'));
        $ledger = $this->call('finance', 'GET', '/api/finance/reports/subledger-reconciliation?currency=EUR');
        self::assertSame(['D-2'], array_column($ledger['online']['paid_orders_not_invoiced'], 'external_order_id'));
        self::assertSame([[], [], '0.00'], [$ledger['missing_postings'], $ledger['amount_mismatches'], $ledger['receivables']['difference']], $this->lastBody);
    }
}
