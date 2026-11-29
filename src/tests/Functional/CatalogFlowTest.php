<?php

namespace App\Tests\Functional;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Phase 12, catalog: categories, catalog items with variants, product shipping and customs data, bundles that move
 * their components' stock, digital goods without stock, sale prices, tax-inclusive channels, pictures and CSV.
 */
final class CatalogFlowTest extends ApiTestCase
{
    /** @var array{client: int, warehouse: int, supplier: int} */
    private array $fixture;
    /** @var list<string> */
    private array $tempFiles = [];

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
            'warehouse' => $this->call('admin', 'POST', '/api/inventory/warehouses', ['code' => 'MAIN', 'name' => 'Main'], 201)['id'],
            'supplier' => $this->call('admin', 'POST', '/api/inventory/suppliers', ['code' => 'SUP', 'name' => 'Supplier'], 201)['id'],
        ];
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $body */
    private function call(string $as, string $method, string $uri, array $body = [], int $expected = 200): array
    {
        self::assertSame($expected, $this->callAs($as, $method, $uri, $body === [] ? '{}' : json_encode($body)), $method.' '.$uri.': '.$this->lastBody);

        return $this->json();
    }

    private function product(string $sku, string $price = '10.00'): int
    {
        return $this->call('finance', 'POST', '/api/products', ['sku' => $sku, 'name' => $sku, 'currency' => 'EUR', 'unit_price' => $price], 201)['id'];
    }

    /** @param array<int, int> $quantities by product id */
    private function receive(array $quantities): void
    {
        $items = [];
        foreach ($quantities as $id => $quantity) {
            $items[] = ['product_id' => $id, 'quantity' => $quantity, 'unit_cost' => '2.00'];
        }
        $po = $this->call('inventory', 'POST', '/api/inventory/purchase-orders', ['supplier_id' => $this->fixture['supplier'], 'currency' => 'EUR', 'ordered_at' => '2026-11-01', 'items' => $items], 201)['id'];
        $this->call('inventory', 'POST', "/api/inventory/purchase-orders/$po/receipts", ['warehouse_id' => $this->fixture['warehouse'], 'received_at' => '2026-11-02', 'items' => array_map(static fn (array $item): array => ['product_id' => $item['product_id'], 'quantity' => $item['quantity']], $items)], 201);
    }

    private function onHand(int $product): int
    {
        foreach ($this->call('user', 'GET', '/api/inventory/stock') as $row) {
            if (($row['product_id'] ?? null) === $product) {
                return $row['quantity_on_hand'];
            }
        }

        return 0;
    }

    private function channel(array $fields = []): int
    {
        return $this->call('shop', 'POST', '/api/ecommerce/channels', $fields + ['code' => 'web', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse'], 'allow_backorders' => true], 201)['id'];
    }

    private function import(int $channel, string $id, array $lines, int $expected = 201): array
    {
        return $this->call('cs', 'POST', "/api/ecommerce/channels/$channel/orders", ['external_order_id' => $id, 'placed_at' => '2026-11-28T10:00:00+01:00', 'customer' => ['name' => 'Ann', 'email' => 'ann@example.test'], 'shipping_address' => 'Main St 1', 'lines' => $lines], $expected);
    }

    public function test_categories_items_and_variants(): void
    {
        self::assertSame(403, $this->callAs('cs', 'POST', '/api/ecommerce/catalog/categories', '{"code":"x","name":"X"}'));
        $clothing = $this->call('shop', 'POST', '/api/ecommerce/catalog/categories', ['code' => 'Clothing', 'name' => 'Clothing'], 201);
        self::assertSame('clothing', $clothing['code']);
        $shirts = $this->call('shop', 'POST', '/api/ecommerce/catalog/categories', ['code' => 'shirts', 'name' => 'Shirts', 'parent_id' => $clothing['id']], 201);
        $tees = $this->call('shop', 'POST', '/api/ecommerce/catalog/categories', ['code' => 'tees', 'name' => 'T-shirts', 'parent_id' => $shirts['id']], 201);
        self::assertSame('Clothing › Shirts › T-shirts', $tees['path']);
        self::assertInvalid($this->callAs('shop', 'POST', '/api/ecommerce/catalog/categories', json_encode(['code' => 'deep', 'name' => 'Deep', 'parent_id' => $tees['id']])), 'three levels at most');
        self::assertInvalid($this->callAs('shop', 'PUT', '/api/ecommerce/catalog/categories/'.$clothing['id'], json_encode(['code' => 'clothing', 'name' => 'Clothing', 'parent_id' => $tees['id']])), 'no cycles');
        self::assertSame(409, $this->callAs('shop', 'POST', '/api/ecommerce/catalog/categories', '{"code":"tees","name":"Again"}'));

        self::assertInvalid($this->callAs('shop', 'POST', '/api/ecommerce/catalog/items', json_encode(['code' => 'tee', 'name' => 'Tee', 'attributes' => ['size', 'size']])));
        $item = $this->call('shop', 'POST', '/api/ecommerce/catalog/items', ['code' => 'basic-tee', 'name' => 'Basic tee', 'description' => "Soft **organic** cotton.", 'category_id' => $tees['id'], 'attributes' => ['Size', 'colour']], 201);
        self::assertSame([['size', 'colour'], 'tees', []], [$item['attributes'], $item['category']['code'], $item['variants']]);

        $variants = '/api/ecommerce/catalog/items/'.$item['id'].'/variants';
        $variant = static fn (string $sku, string $size, string $colour, array $extra = []): array => $extra + ['sku' => $sku, 'attributes' => ['size' => $size, 'colour' => $colour], 'currency' => 'EUR', 'unit_price' => '19.90'];
        self::assertInvalid($this->callAs('shop', 'POST', $variants, json_encode(['variants' => [$variant('TEE-S-RED', 'S', 'Red'), ['sku' => 'TEE-M', 'attributes' => ['size' => 'M'], 'currency' => 'EUR', 'unit_price' => '19.90']]])), 'every attribute needs a value');
        self::assertSame(409, $this->callAs('shop', 'POST', $variants, json_encode(['variants' => [$variant('TEE-S-RED', 'S', 'Red'), $variant('TEE-S-RED-2', 's', 'red')]])), 'attribute values are unique per item');
        self::assertInvalid($this->callAs('shop', 'POST', $variants, json_encode(['variants' => [$variant('TEE-S-RED', 'S', 'Red', ['barcode' => '4006381333932'])]])), 'check digit');
        $created = $this->call('shop', 'POST', $variants, ['variants' => [$variant('TEE-S-RED', 'S', 'Red', ['barcode' => '4006381333931', 'weight_grams' => 180, 'hs_code' => '6109.10', 'origin_country' => 'pt']), $variant('TEE-M-RED', 'M', 'Red')]], 201);
        self::assertSame(['TEE-M-RED', 'TEE-S-RED'], array_column($created['variants'], 'sku'), 'nothing was stored by the refused batches');
        $small = $created['variants'][1];
        self::assertSame(['Basic tee – S / Red', '4006381333931', 180, '610910', 'PT', ['colour' => 'Red', 'size' => 'S']], [$small['name'], $small['barcode'], $small['weight_grams'], $small['hs_code'], $small['origin_country'], $small['attributes']]);
        self::assertSame(409, $this->callAs('shop', 'POST', $variants, json_encode(['variants' => [$variant('TEE-L-RED', 'L', 'Red', ['barcode' => '4006381333931'])]])), 'barcodes are unique');
        self::assertSame(409, $this->callAs('shop', 'PUT', '/api/ecommerce/catalog/items/'.$item['id'], json_encode(['code' => 'basic-tee', 'name' => 'Basic tee', 'attributes' => ['size']])), 'attributes are fixed once variants exist');
        $renamed = $this->call('shop', 'PUT', '/api/ecommerce/catalog/items/'.$item['id'], ['code' => 'basic-tee', 'name' => 'Basic T-shirt', 'attributes' => ['size', 'colour'], 'category_id' => $shirts['id']]);
        self::assertSame(['Basic T-shirt', 'shirts', 2], [$renamed['name'], $renamed['category']['code'], count($renamed['variants'])]);

        // Product data checks.
        $describe = '/api/ecommerce/catalog/products/'.$small['id'];
        self::assertInvalid($this->callAs('shop', 'PUT', $describe, '{"origin_country":"PRT"}'));
        self::assertInvalid($this->callAs('shop', 'PUT', $describe, '{"hs_code":"12"}'));
        self::assertInvalid($this->callAs('shop', 'PUT', $describe, '{"weight_grams":0}'));
        self::assertInvalid($this->callAs('shop', 'PUT', $describe, '{"kind":"digital"}'), 'a digital good has no weight');
        self::assertSame([200, 300, 20], array_values(array_intersect_key($this->call('shop', 'PUT', $describe, ['length_mm' => 200, 'width_mm' => 300, 'height_mm' => 20]), array_flip(['length_mm', 'width_mm', 'height_mm']))));
        self::assertSame(403, $this->callAs('cs', 'PUT', $describe, '{}'));
        self::assertSame(404, $this->callAs('cs', 'GET', '/api/ecommerce/catalog/products/9999'));
        self::assertCount(1, $this->call('cs', 'GET', '/api/ecommerce/catalog/items'));
    }

    public function test_bundles_move_the_stock_of_their_components_as_sold(): void
    {
        $mug = $this->product('MUG');
        $tea = $this->product('TEA');
        $gift = $this->product('GIFT-SET', '25.00');
        $this->receive([$mug => 5, $tea => 10]);
        self::assertSame(409, $this->callAs('shop', 'PUT', "/api/ecommerce/catalog/products/$gift/components", json_encode(['components' => [['product_id' => $mug, 'quantity' => 1]]])), 'not a bundle yet');
        self::assertSame('bundle', $this->call('shop', 'PUT', "/api/ecommerce/catalog/products/$gift", ['kind' => 'bundle'])['kind']);
        $channel = $this->channel();
        $this->import($channel, 'G-0', [['product_id' => $gift, 'quantity' => 1, 'unit_price' => '25.00']], 400);
        self::assertStringContainsString('no components', $this->json()['error']);
        self::assertInvalid($this->callAs('shop', 'PUT', "/api/ecommerce/catalog/products/$gift/components", json_encode(['components' => [['product_id' => $gift, 'quantity' => 1]]])));
        $bundle = $this->call('shop', 'PUT', "/api/ecommerce/catalog/products/$gift/components", ['components' => [['product_id' => $mug, 'quantity' => 1], ['product_id' => $tea, 'quantity' => 2]]]);
        self::assertSame([['MUG', 1], ['TEA', 2]], array_map(static fn (array $c): array => [$c['sku'], $c['quantity']], $bundle['components']));
        self::assertSame(409, $this->callAs('shop', 'PUT', "/api/ecommerce/catalog/products/$mug", '{"kind":"digital"}'), 'stock has moved: the kind is fixed');
        self::assertSame(409, $this->callAs('admin', 'POST', '/api/inventory/adjustments', json_encode(['product_id' => $gift, 'warehouse_id' => $this->fixture['warehouse'], 'quantity_delta' => 1, 'reason' => 'x'])), 'a bundle holds no stock');

        // Two gift sets reserve two mugs and four tea packs.
        $order = $this->import($channel, 'G-1', [['product_id' => $gift, 'quantity' => 2, 'unit_price' => '25.00']]);
        self::assertSame(['imported', 'reserved'], array_column($order['events'], 'type'));
        self::assertStringContainsString('2 × MUG, 4 × TEA', $order['events'][1]['message']);
        self::assertFalse($order['waiting_for_stock']);
        // Changing the bundle later does not change what the placed order ships.
        $this->call('shop', 'PUT', "/api/ecommerce/catalog/products/$gift/components", ['components' => [['product_id' => $mug, 'quantity' => 3]]]);

        $shipment = $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => [['product_id' => $gift, 'quantity' => 2]]], 201)['id'];
        self::assertContains($shipment, array_column($this->call('user', 'GET', '/api/inventory/sales-shipments/pending'), 'shipment_id'));
        $this->call('inventory', 'POST', "/api/inventory/sales-shipments/$shipment/dispatch", ['warehouse_id' => $this->fixture['warehouse']]);
        self::assertSame([3, 6], [$this->onHand($mug), $this->onHand($tea)]);
        $shipped = $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id']);
        self::assertSame([0, 0], [$shipped['lines'][0]['reserved'], $shipped['lines'][0]['waiting']]);

        // A returned gift set comes back as its components as sold.
        $this->call('inventory', 'POST', '/api/inventory/returns', ['return_type' => 'customer', 'source_type' => 'sales_shipment', 'source_id' => $shipment, 'warehouse_id' => $this->fixture['warehouse'], 'returned_at' => '2026-11-29', 'items' => [['product_id' => $gift, 'quantity' => 1]]], 201);
        self::assertSame([4, 8], [$this->onHand($mug), $this->onHand($tea)]);
    }

    public function test_digital_goods_move_no_stock(): void
    {
        $ebook = $this->product('EBOOK', '5.00');
        $this->call('shop', 'PUT', "/api/ecommerce/catalog/products/$ebook", ['kind' => 'digital']);
        self::assertSame(409, $this->callAs('admin', 'POST', '/api/inventory/adjustments', json_encode(['product_id' => $ebook, 'warehouse_id' => $this->fixture['warehouse'], 'quantity_delta' => 1, 'reason' => 'x'])));
        $channel = $this->channel(['allow_backorders' => false]);
        $order = $this->import($channel, 'E-1', [['product_id' => $ebook, 'quantity' => 1, 'unit_price' => '5.00']]);
        self::assertSame([false, 0], [$order['waiting_for_stock'], $order['lines'][0]['waiting']], 'nothing to reserve, so no backorder either');
        $shipment = $this->call('user', 'POST', '/api/sales-orders/'.$order['sales_order_id'].'/shipments', ['items' => [['product_id' => $ebook, 'quantity' => 1]]], 201)['id'];
        self::assertNotContains($shipment, array_column($this->call('user', 'GET', '/api/inventory/sales-shipments/pending'), 'shipment_id'));
        self::assertSame(409, $this->callAs('inventory', 'POST', "/api/inventory/sales-shipments/$shipment/dispatch", json_encode(['warehouse_id' => $this->fixture['warehouse']])));
        self::assertStringContainsString('digital goods only', $this->json()['error']);
        self::assertSame('shipped', $this->call('cs', 'GET', '/api/ecommerce/orders/'.$order['id'])['fulfilment']);
    }

    public function test_sale_prices_and_tax_inclusive_channels(): void
    {
        $mug = $this->product('MUG');
        $this->receive([$mug => 5]);
        $channel = $this->channel(['prices_include_tax' => true]);
        self::assertTrue($this->call('cs', 'GET', '/api/ecommerce/channels')[0]['prices_include_tax']);
        $listing = "/api/ecommerce/channels/$channel/listings/$mug";
        self::assertInvalid($this->callAs('shop', 'PUT', $listing, json_encode(['price' => '12.00', 'published' => true, 'sale' => ['price' => '12.00']])), 'a sale price is lower');
        self::assertInvalid($this->callAs('shop', 'PUT', $listing, json_encode(['price' => '12.00', 'published' => true, 'sale' => ['price' => '9.00', 'from' => '2026-12-01', 'until' => '2026-11-01']])));
        $future = $this->call('shop', 'PUT', $listing, ['price' => '12.00', 'published' => true, 'sale' => ['price' => '9.00', 'from' => '2099-01-01']]);
        self::assertSame(['12.00', '9.00'], [$future['current_price'], $future['sale']['price']]);
        $now = $this->call('shop', 'PUT', $listing, ['price' => '12.00', 'published' => true, 'sale' => ['price' => '9.00', 'until' => '2099-01-01']]);
        self::assertSame('9.00', $now['current_price']);
        self::assertSame('9.00', $this->import($channel, 'S-1', [['sku' => 'MUG', 'quantity' => 1]])['lines'][0]['unit_price'], 'the running sale price is charged');
        self::assertNull($this->call('shop', 'PUT', $listing, ['price' => '12.00', 'published' => true])['sale'], 'leaving the sale out ends it');
        self::assertSame(409, $this->callAs('shop', 'PUT', "/api/ecommerce/channels/$channel", json_encode(['code' => 'WEB', 'name' => 'Webshop', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $this->fixture['client'], 'warehouse_id' => $this->fixture['warehouse'], 'prices_include_tax' => false])), 'fixed once orders exist');
    }

    public function test_catalog_csv_export_and_import(): void
    {
        $this->call('shop', 'POST', '/api/ecommerce/catalog/items', ['code' => 'tee', 'name' => 'Tee', 'attributes' => ['size']], 201);
        $this->product('=HYPERLINK("x")');
        self::assertSame(200, $this->callAs('cs', 'GET', '/api/ecommerce/catalog/export'));
        self::assertStringStartsWith('sku,name,kind,catalog_item', $this->lastBody);
        self::assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $this->lastBody, 'formula cells are neutralized');

        $csv = "sku,name,kind,catalog_item,attributes,barcode,weight_grams,currency,unit_price,active\n"
            ."TEE-S,Tee S,physical,tee,size=S,4006381333931,150,EUR,15.00,yes\n"
            ."TEE-M,Tee M,physical,tee,size=M,,160,EUR,15.00,yes\n";
        self::assertSame(403, $this->callAs('cs', 'POST', '/api/ecommerce/catalog/import', $csv));
        $dry = $this->import_csv($csv, true);
        self::assertSame([2, 0, true], [$dry['created'], $dry['updated'], $dry['dry_run']]);
        self::assertCount(0, $this->call('cs', 'GET', '/api/ecommerce/catalog/items')[0]['variants'], 'a dry run stores nothing');
        $done = $this->import_csv($csv);
        self::assertSame([2, 0], [$done['created'], $done['updated']]);
        self::assertSame(['TEE-M', 'TEE-S'], array_column($this->call('cs', 'GET', '/api/ecommerce/catalog/items')[0]['variants'], 'sku'));

        // One faulty row stores nothing and every problem is reported.
        $bad = "sku,name,currency,unit_price,weight_grams,catalog_item,attributes\n"
            ."TEE-S,Tee S renamed,EUR,16.00,,tee,size=S\n"
            ."TEE-L,Tee L,EUR,abc,,tee,size=L\n"
            ."TEE-X,Tee X,EUR,1.00,heavy,nothing,\n"
            ."TEE-S,Twice,EUR,1.00,,,\n";
        self::assertSame(422, $this->callAs('shop', 'POST', '/api/ecommerce/catalog/import', $bad), $this->lastBody);
        $report = $this->json();
        self::assertCount(3, $report['errors']);
        self::assertStringStartsWith('Row 3:', $report['errors'][0]);
        self::assertStringContainsString('appears twice', $report['errors'][2]);
        self::assertSame('Tee S', $this->call('cs', 'GET', '/api/ecommerce/catalog/items')[0]['variants'][1]['name']);
        self::assertInvalid($this->callAs('shop', 'POST', '/api/ecommerce/catalog/import', "sku,colour\nA,B\n"), 'unknown and missing columns');
        $update = $this->import_csv("sku,name,currency,unit_price,catalog_item,attributes\nTEE-S,Tee S renamed,EUR,16.00,tee,size=S\n");
        self::assertSame([0, 1], [$update['created'], $update['updated']]);
    }

    public function test_pictures_are_checked_stored_and_served(): void
    {
        $item = $this->call('shop', 'POST', '/api/ecommerce/catalog/items', ['code' => 'mug', 'name' => 'Mug'], 201)['id'];
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        self::assertInvalid($this->upload("/api/ecommerce/catalog/items/$item/images", $png, ''), 'alt text is required');
        self::assertInvalid($this->upload("/api/ecommerce/catalog/items/$item/images", 'not a picture', 'Mug'));
        self::assertSame(201, $this->upload("/api/ecommerce/catalog/items/$item/images", $png, 'White mug, front'), $this->lastBody);
        $image = $this->json();
        self::assertSame(['image/png', 'White mug, front', 0], [$image['mime_type'], $image['alt_text'], $image['position']]);
        self::assertSame(200, $this->callAs('cs', 'GET', "/api/ecommerce/catalog/items/$item/images/".$image['id']));
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertSame(404, $this->callAs('cs', 'GET', '/api/ecommerce/catalog/items/'.($item + 1).'/images/'.$image['id']));
        self::assertSame(403, $this->callAs('cs', 'DELETE', "/api/ecommerce/catalog/items/$item/images/".$image['id']));
        self::assertSame(204, $this->callAs('shop', 'DELETE', "/api/ecommerce/catalog/items/$item/images/".$image['id']));
        self::assertSame([], $this->call('cs', 'GET', "/api/ecommerce/catalog/items/$item")['images']);
    }

    private function import_csv(string $csv, bool $dryRun = false): array
    {
        self::assertSame(200, $this->callAs('shop', 'POST', '/api/ecommerce/catalog/import'.($dryRun ? '?dry_run=1' : ''), $csv), $this->lastBody);

        return $this->json();
    }

    private function upload(string $uri, string $content, string $alt): int
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'catalog');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $managed = static::getContainer()->get(EntityManagerInterface::class)->find(User::class, $this->users['shop']->getId());
        $this->client->loginUser($managed, 'api');
        $this->client->request('POST', $uri, ['alt_text' => $alt], ['file' => new UploadedFile($path, 'mug.png', null, null, true)]);
        $this->lastBody = (string) $this->client->getResponse()->getContent();

        return $this->client->getResponse()->getStatusCode();
    }
}
