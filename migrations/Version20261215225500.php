<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215225500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Team SMS rules and daily, at-most-once reminder claims; no rules enabled by default';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE sms_reminder_rules (
            team_id VARCHAR(36) NOT NULL REFERENCES teams (id) ON DELETE CASCADE,
            owner_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            event VARCHAR(32) NOT NULL, send_at VARCHAR(5) NOT NULL,
            enabled BOOLEAN NOT NULL, message VARCHAR(160) NOT NULL,
            PRIMARY KEY (team_id, event)
        )');
        $this->addSql('CREATE INDEX idx_sms_reminder_owner ON sms_reminder_rules (owner_id)');
        $this->addSql('CREATE TABLE sms_reminder_attempts (
            team_id VARCHAR(36) NOT NULL REFERENCES teams (id) ON DELETE CASCADE,
            user_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            event VARCHAR(32) NOT NULL, local_day DATE NOT NULL,
            outcome VARCHAR(24) NOT NULL, recorded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
            PRIMARY KEY (team_id, user_id, event, local_day)
        )');
        $this->addSql('CREATE UNIQUE INDEX uniq_sms_reminder_user_event_day ON sms_reminder_attempts (user_id, event, local_day)');
        $this->addSql('CREATE INDEX idx_sms_reminder_day ON sms_reminder_attempts (local_day)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sms_reminder_attempts');
        $this->addSql('DROP TABLE sms_reminder_rules');
    }
}
