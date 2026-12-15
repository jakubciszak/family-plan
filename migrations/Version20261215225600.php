<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215225600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persistent, concurrent-safe per-sender cooldown for manual SMS';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sms_manual_cooldowns (
            sender_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            eligible_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
            PRIMARY KEY (sender_id)
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sms_manual_cooldowns');
    }
}
