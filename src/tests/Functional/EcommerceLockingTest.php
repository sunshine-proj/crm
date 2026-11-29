<?php

namespace App\Tests\Functional;

use App\Entity\OnlineOrder;
use App\Entity\Product;
use App\Entity\User;
use App\Entity\Warehouse;
use App\Service\Ecommerce\StockReservations;
use App\Service\StockLedger;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Phase 12, reservation under real concurrency (PostgreSQL only; run with TEST_DATABASE_URL): while another
 * connection holds the warehouse row, neither reserving for an online order nor recording a stock movement gets past
 * it, so a reservation and a dispatch can never both see the same free unit. Once the lock goes, both proceed.
 */
final class EcommerceLockingTest extends ApiTestCase
{
    public function test_reserving_and_stock_movements_wait_for_the_same_warehouse_lock(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            self::markTestSkipped('Row locks are only meaningful on PostgreSQL (TEST_DATABASE_URL).');
        }
        $user = (new User())->setEmail('cs@example.test')->setPasswordHash('x')->setRoles(['ROLE_CUSTOMER_SERVICE', 'ROLE_ECOMMERCE_MANAGER']);
        $entityManager->persist($user);
        $entityManager->flush();
        $this->users['cs'] = $user;
        self::assertSame(200, $this->callAs('admin', 'PUT', '/api/settings/modules/ecommerce', json_encode(['enabled' => true, 'settings' => ['reserve_on_payment' => true]])), $this->lastBody);
        self::assertSame(201, $this->callAs('admin', 'POST', '/api/clients', '{"title":"Web","notes":"n"}'));
        $client = $this->json()['id'];
        self::assertSame(201, $this->callAs('admin', 'POST', '/api/inventory/warehouses', '{"code":"MAIN","name":"Main"}'));
        $warehouseId = $this->json()['id'];
        self::assertSame(201, $this->callAs('finance', 'POST', '/api/products', '{"sku":"MUG","name":"Mug","currency":"EUR","unit_price":"5.00"}'));
        $productId = $this->json()['id'];
        self::assertSame(201, $this->callAs('cs', 'POST', '/api/ecommerce/channels', json_encode(['code' => 'web', 'name' => 'Web', 'kind' => 'own_webshop', 'currency' => 'EUR', 'client_id' => $client, 'warehouse_id' => $warehouseId, 'allow_backorders' => true])));
        $channel = $this->json()['id'];
        self::assertSame(201, $this->callAs('cs', 'POST', "/api/ecommerce/channels/$channel/orders", json_encode(['external_order_id' => 'L-1', 'placed_at' => '2026-11-28', 'customer' => ['name' => 'A', 'email' => 'a@example.test'], 'shipping_address' => 'S', 'lines' => [['sku' => 'MUG', 'quantity' => 1, 'unit_price' => '5.00']]])), $this->lastBody);
        $orderId = $this->json()['id'];

        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $connection = $entityManager->getConnection();
        $order = $entityManager->find(OnlineOrder::class, $orderId);
        $warehouse = $entityManager->find(Warehouse::class, $warehouseId);
        $product = $entityManager->find(Product::class, $productId);
        $other = DriverManager::getConnection($connection->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT id FROM warehouse WHERE id = ? FOR UPDATE', [$warehouseId]);
        $connection->executeStatement("SET lock_timeout = '300ms'");
        try {
            foreach ([
                'reserving' => fn () => static::getContainer()->get(StockReservations::class)->reserve($order),
                'a stock movement' => fn () => static::getContainer()->get(StockLedger::class)->record($product, $warehouse, 'adjustment_in', 1, 'adjustment', null, new \DateTimeImmutable(), 'test'),
            ] as $what => $operation) {
                $connection->beginTransaction();
                try {
                    $operation();
                    self::fail($what.' did not wait for the warehouse lock');
                } catch (DriverException $exception) {
                    // 55P03: lock_not_available, raised by lock_timeout.
                    self::assertSame('55P03', $exception->getSQLState(), $what.' waited for the warehouse lock');
                } finally {
                    $connection->rollBack();
                }
            }
        } finally {
            $other->rollBack();
            $other->close();
        }
        $connection->beginTransaction();
        static::getContainer()->get(StockReservations::class)->reserve($order);
        $connection->commit();
        $connection->executeStatement('SET lock_timeout = 0');
    }
}
