<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Expiring SMS grants for verified guardians and children in the same team';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE guardian_sms_grants (
            team_id VARCHAR(36) NOT NULL REFERENCES teams (id) ON DELETE CASCADE,
            guardian_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            child_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            guardian_membership_id VARCHAR(36) NOT NULL,
            child_membership_id VARCHAR(36) NOT NULL,
            expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            required BOOLEAN NOT NULL DEFAULT FALSE,
            phone_fingerprint VARCHAR(64) DEFAULT NULL,
            PRIMARY KEY (team_id, guardian_id, child_id),
            CHECK (guardian_id <> child_id)
        )');
        $this->addSql('CREATE INDEX idx_guardian_sms_child ON guardian_sms_grants (child_id)');
        $this->addSql('CREATE INDEX idx_guardian_sms_guardian ON guardian_sms_grants (guardian_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE guardian_sms_grants');
    }
}
