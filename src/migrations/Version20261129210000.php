<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Phase 12, accounting: a sales channel may post its invoices' revenue to its own revenue account.
 */
final class Version20261129210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Revenue account per sales channel';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sales_channel ADD revenue_account_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE sales_channel ADD CONSTRAINT FK_AC00F2271269BA99 FOREIGN KEY (revenue_account_id) REFERENCES ledger_account (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_AC00F2271269BA99 ON sales_channel (revenue_account_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sales_channel DROP CONSTRAINT FK_AC00F2271269BA99');
        $this->addSql('DROP INDEX IDX_AC00F2271269BA99');
        $this->addSql('ALTER TABLE sales_channel DROP revenue_account_id');
    }
}
