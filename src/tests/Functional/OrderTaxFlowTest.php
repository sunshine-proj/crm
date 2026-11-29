<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, order totals: VAT treatment per destination and buyer (domestic, OSS, reverse charge, export), tax-
 * inclusive channels, shipping charges, discounts, and draft invoices built from the totals fixed at import.
 */
final class OrderTaxFlowTest extends ApiTestCase
{
    /** @var array{client: int, business: int, warehouse: int} */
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
        $this->fixture = [
            'client' => $this->call('admin', 'POST', '/api/clients', ['title' => 'Webshop customers', 'notes' => 'n'], 201)['id'],
            'business' => $this->call('admin', 'POST', '/api/clients', ['title' => 'Bistro GmbH', 'notes' => 'n', 'legal_name' => 'Bistro GmbH', 'vat_number' => 'DE123456789', 'country_code' => 'DE'], 201)['id'],
            'warehouse' => $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'],
        ];
        $this->call('finance', 'POST', '/api/products', ['sku' => 'MUG', 'name' => 'Mug', 'currency' => 'EUR', 'unit_price' => '10.00'], 201);
        $this->call('finance', 'POST', '/api/products', ['sku' => 'CAP', 'name' => 'Cap', 'currency' => 'EUR', 'unit_price' => '20.00'], 201);
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    private function validateTax(string $country, string $rounding = 'per_rate_group'): void
    {
        $this->call('admin', 'PUT', '/api/settings', ['country_code' => $country, 'default_currency' => 'EUR', 'retention_years' => 10]);
        $this->call('admin', 'POST', '/api/jurisdiction/standard-tax-code', [], 201);
        $this->call('admin', 'POST', '/api/jurisdiction/validations', ['country_code' => $country, 'adviser_name' => 'A. Adviser', 'adviser_firm' => 'Tax Firm', 'reference' => 'Opinion 1', 'validated_on' => '2026-02-01', 'scope' => 'tax', 'rounding' => $rounding], 201);
    }

    private function taxCode(string $code, int $rate): void
    {
        $this->call('admin', 'POST', '/api/finance/tax-codes', ['code' => $code, 'name' => $code, 'rate_percent' => sprintf('%d.%02d', intdiv($rate, 100), $rate % 100), 'active' => true], 201);
    }

    private function channel(bool $taxInclusive): int
    {
        return $this->call('shop', 'POST', '/api/ecommerce/channels', ['code' => $taxInclusive ? 'B2C' : 'B2B', 'name' => $taxInclusive ? 'Shop' : 'Trade shop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse'], 'allow_backorders' => true, 'prices_include_tax' => $taxInclusive], 201)['id'];
    }

    private function import(int $channel, string $id, string $country, array $extra = [], int $expected = 201): array
    {
        return $this->call('cs', 'POST', "/api/ecommerce/channels/$channel/orders", $extra + [
            'external_order_id' => $id, 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'],
            'shipping_address' => ['name' => 'Ann', 'line1' => 'Street 1', 'postal_code' => '1000', 'city' => 'Town', 'country' => $country],
            'lines' => [['sku' => 'MUG', 'quantity' => 2, 'unit_price' => '12.10'], ['sku' => 'CAP', 'quantity' => 1, 'unit_price' => '24.20']],
        ], $expected);
    }

    public function test_untaxed_until_tax_rules_are_validated_with_shipping_and_discount(): void
    {
        $order = $this->import($this->channel(true), 'U-1', 'LV', ['shipping' => ['amount' => '4.95'], 'discount' => ['amount' => '4.84', 'code' => 'WELCOME']]);
        self::assertSame(['untaxed', '0.00', '48.51', '4.84', 'WELCOME', '4.95'], [$order['totals']['treatment'], $order['totals']['tax'], $order['totals']['gross'], $order['totals']['discount'], $order['totals']['discount_code'], $order['totals']['shipping_gross']]);
        self::assertSame('48.51', $order['total'], 'the customer pays goods less discount plus shipping');
        self::assertSame(['2.42', '2.42'], array_column($order['lines'], 'discount'), 'the discount is spread by line amount');
        self::assertSame(['21.78', '21.78'], array_column($order['lines'], 'line_total'));
        self::assertInvalid($this->callAs('cs', 'POST', '/api/ecommerce/channels/1/orders', json_encode(['external_order_id' => 'U-2', 'placed_at' => '2026-11-28', 'customer' => ['name' => 'A', 'email' => 'a@example.test'], 'shipping_address' => 'S', 'lines' => [['sku' => 'MUG', 'quantity' => 1, 'unit_price' => '1.00']], 'discount' => ['amount' => '2.00']])));
        self::assertInvalid($this->callAs('cs', 'POST', '/api/ecommerce/channels/1/orders', json_encode(['external_order_id' => 'U-3', 'placed_at' => '2026-11-28', 'customer' => ['name' => 'A', 'email' => 'a@example.test'], 'shipping_address' => 'S', 'lines' => [['sku' => 'MUG', 'quantity' => 1, 'unit_price' => '1.00']], 'shipping' => ['amount' => '-1']])));
    }

    public function test_treatment_follows_destination_and_buyer(): void
    {
        $this->validateTax('LV');
        $shop = $this->channel(true);
        // Domestic, tax-inclusive: 21 % is inside the prices the customer saw.
        $home = $this->import($shop, 'T-1', 'LV', ['shipping' => ['amount' => '6.05']]);
        self::assertSame(['domestic', 'LV-STD', 2100, '45.00', '9.45', '54.45'], [$home['totals']['treatment'], $home['totals']['tax_code'], $home['totals']['rate_bp'], $home['totals']['net'], $home['totals']['tax'], $home['totals']['gross']]);
        self::assertSame(['5.00', '1.05'], [$home['totals']['shipping_net'], $home['totals']['shipping_tax']]);

        // To Germany without OSS: home VAT. With OSS, German VAT needs its code first.
        self::assertSame('domestic', $this->import($shop, 'T-2', 'DE')['totals']['treatment']);
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['oss_registered' => true]])));
        $this->import($shop, 'T-3', 'DE', [], 409);
        self::assertStringContainsString('No active destination VAT code is set for DE', $this->json()['error']);
        $this->taxCode('DE-OSS', 1900);
        self::assertSame(403, $this->callAs('cs', 'PUT', '/api/ecommerce/tax-rates', '{"kind":"destination","country":"DE","tax_code":"DE-OSS"}'));
        self::assertInvalid($this->callAs('finance', 'PUT', '/api/ecommerce/tax-rates', '{"kind":"destination","country":"US","tax_code":"DE-OSS"}'));
        $this->call('finance', 'PUT', '/api/ecommerce/tax-rates', ['kind' => 'destination', 'country' => 'de', 'tax_code' => 'DE-OSS']);
        $oss = $this->import($shop, 'T-3', 'DE');
        self::assertSame(['oss', 'DE-OSS', 1900, '48.40'], [$oss['totals']['treatment'], $oss['totals']['tax_code'], $oss['totals']['rate_bp'], $oss['totals']['gross']]);
        self::assertSame('40.67', $oss['totals']['net'], '48.40 / 1.19, rounded once');

        // An EU business with a VAT number: reverse charge, on a net-price channel.
        $trade = $this->channel(false);
        $this->call('cs', 'POST', '/api/ecommerce/customers', ['name' => 'Chef', 'email' => 'chef@bistro.test', 'client_id' => $this->fixture['business']], 201);
        $this->taxCode('RC', 0);
        $this->taxCode('EXPORT', 0);
        self::assertInvalid($this->callAs('finance', 'PUT', '/api/ecommerce/tax-rates', '{"kind":"export","tax_code":"DE-OSS"}'), 'zero rate only');
        $this->call('finance', 'PUT', '/api/ecommerce/tax-rates', ['kind' => 'reverse_charge', 'tax_code' => 'RC']);
        $this->call('finance', 'PUT', '/api/ecommerce/tax-rates', ['kind' => 'export', 'tax_code' => 'EXPORT']);
        $b2b = $this->import($trade, 'T-4', 'DE', ['customer' => ['name' => 'Chef', 'email' => 'chef@bistro.test']]);
        self::assertSame(['reverse_charge', 'RC', '0.00', '48.40', 'Bistro GmbH'], [$b2b['totals']['treatment'], $b2b['totals']['tax_code'], $b2b['totals']['tax'], $b2b['totals']['gross'], $b2b['bill_to']]);
        // Outside the EU: zero-rated export.
        self::assertSame(['export', '48.40'], array_values(array_intersect_key($this->import($trade, 'T-5', 'US')['totals'], array_flip(['treatment', 'gross']))));
        // Net channel, domestic: tax on top.
        self::assertSame(['48.40', '10.16', '58.56'], array_values(array_intersect_key($this->import($trade, 'T-6', 'LV')['totals'], array_flip(['net', 'tax', 'gross']))));
        self::assertCount(3, $this->call('cs', 'GET', '/api/ecommerce/tax-rates'));
    }

    public function test_invoices_come_from_the_fixed_totals(): void
    {
        $this->validateTax('LV', 'per_line');
        $shop = $this->channel(true);
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['auto_invoice' => 1]]);
        self::assertSame(400, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['settings' => ['auto_invoice' => 3]])));
        $order = $this->import($shop, 'I-1', 'LV', ['shipping' => ['amount' => '4.99'], 'discount' => ['amount' => '1.00'], 'billing_address' => ['name' => 'Ann Invoice', 'line1' => 'Bill St 2', 'postal_code' => '1001', 'city' => 'Riga', 'country' => 'LV']]);
        self::assertNull($order['invoice'], 'not paid yet');
        $paid = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$order['id'].'/payment', ['reference' => 'psp_1']);
        self::assertSame(['draft', $order['totals']['gross']], [$paid['invoice']['status'], $paid['invoice']['total']]);
        self::assertContains('invoiced', array_column($paid['events'], 'type'));
        $invoice = $this->call('finance', 'GET', '/api/invoices/'.$paid['invoice']['id']);
        self::assertSame('Ann Invoice', $invoice['client_name']);
        self::assertSame(['LV-STD'], array_values(array_unique(array_column($invoice['items'], 'tax_code'))));
        self::assertSame('Shipping', $invoice['items'][2]['description']);
        self::assertSame($order['totals']['tax'], $invoice['tax_total']);
        self::assertSame(409, $this->callAs('finance', 'PUT', '/api/invoices/'.$paid['invoice']['id'], json_encode(['invoice_date' => '2026-11-29', 'currency' => 'EUR', 'items' => [['description' => 'x', 'amount' => '1.00']]])), 'not editable');

        // Shipping everything completes the order; a second invoice is never made.
        $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => array_map(static fn (array $line): array => ['product_id' => $line['product_id'], 'quantity' => $line['quantity']], $paid['lines'])], 201);
        $shipped = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
        self::assertSame(['invoiced', $paid['invoice']['id']], [$shipped['fulfilment'], $shipped['invoice']['id']]);
        self::assertSame(200, $this->callAs('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/invoice', '{"invoice_date":"2026-11-29"}'), 'already invoiced: the existing invoice');

        // Invoicing on shipment, and cancelling an order with a draft invoice removes the draft.
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['auto_invoice' => 2]]);
        $second = $this->import($shop, 'I-2', 'LV', ['payment' => ['reference' => 'psp_2']]);
        self::assertNull($second['invoice']);
        $this->call('user', 'POST', '/api/sales-orders/'.$second['sales_order_id'].'/shipments', ['items' => [['product_id' => $second['lines'][0]['product_id'], 'quantity' => 2], ['product_id' => $second['lines'][1]['product_id'], 'quantity' => 1]]], 201);
        self::assertSame('draft', $this->call('cs', 'GET', '/api/ecommerce/orders/'.$second['id'])['invoice']['status']);
        $this->call('admin', 'PUT', '/api/settings/modules/ecommerce', ['settings' => ['auto_invoice' => 1]]);
        $third = $this->import($shop, 'I-3', 'LV', ['payment' => ['reference' => 'psp_3']]);
        self::assertSame('draft', $third['invoice']['status']);
        $cancelled = $this->call('cs', 'POST', '/api/ecommerce/orders/'.$third['id'].'/cancel', ['reason' => 'Customer asked']);
        self::assertNull($cancelled['invoice']);
        self::assertContains('invoice_removed', array_column($cancelled['events'], 'type'));
    }
}
