<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Phase 12, business profiles: which profiles are switched on and the modules each one turned on. */
final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Business profiles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE business_profile (profile_key VARCHAR(40) NOT NULL, active BOOLEAN DEFAULT false NOT NULL, added_modules JSON NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_by VARCHAR(180) NOT NULL, PRIMARY KEY (profile_key))');
        $this->addSql("ALTER TABLE business_profile ADD CONSTRAINT chk_business_profile_added CHECK (active OR CAST(added_modules AS TEXT) = '[]')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE business_profile');
    }
}
