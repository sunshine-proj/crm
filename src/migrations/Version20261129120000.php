<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 12, e-commerce second slice: safety stock per channel listing, delivery confirmation of online orders, and
 * reservations that expire when an order stays unpaid.
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E-commerce safety stock, delivery confirmation and expired reservations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE channel_listing ADD safety_stock INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE channel_listing ADD CONSTRAINT chk_channel_listing_safety_stock CHECK (safety_stock >= 0)');
        $this->addSql('ALTER TABLE online_order ADD delivered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql("ALTER TABLE online_order ADD CONSTRAINT chk_online_order_delivery CHECK (delivered_at IS NULL OR status = 'open')");
        $this->addSql('ALTER TABLE stock_reservation DROP CONSTRAINT chk_stock_reservation_state');
        $this->addSql("ALTER TABLE stock_reservation ADD CONSTRAINT chk_stock_reservation_state CHECK (status IN ('active', 'released', 'fulfilled', 'expired') AND quantity >= 0 AND (status <> 'active' OR quantity > 0))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE stock_reservation SET status = 'released' WHERE status = 'expired'");
        $this->addSql('ALTER TABLE stock_reservation DROP CONSTRAINT chk_stock_reservation_state');
        $this->addSql("ALTER TABLE stock_reservation ADD CONSTRAINT chk_stock_reservation_state CHECK (status IN ('active', 'released', 'fulfilled') AND quantity >= 0 AND (status <> 'active' OR quantity > 0))");
        $this->addSql('ALTER TABLE online_order DROP CONSTRAINT chk_online_order_delivery');
        $this->addSql('ALTER TABLE online_order DROP delivered_at');
        $this->addSql('ALTER TABLE channel_listing DROP CONSTRAINT chk_channel_listing_safety_stock');
        $this->addSql('ALTER TABLE channel_listing DROP safety_stock');
    }
}
