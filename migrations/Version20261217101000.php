<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217101000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Transactional outbox and independent publication generations for event-triggered communication workflows';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE communication_workflow_event_publications (
            draft_id VARCHAR(36) NOT NULL PRIMARY KEY,
            team_id VARCHAR(36) NOT NULL,
            owner_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            generation VARCHAR(36) NOT NULL UNIQUE,
            revision INT NOT NULL,
            event_code VARCHAR(80) NOT NULL,
            definition TEXT NOT NULL,
            published_at TIMESTAMPTZ NOT NULL,
            paused_at TIMESTAMPTZ NULL,
            FOREIGN KEY (team_id, draft_id) REFERENCES communication_workflow_drafts (team_id, id) ON DELETE CASCADE
        )');
        $this->addSql('CREATE UNIQUE INDEX workflow_one_event_per_team ON communication_workflow_event_publications (team_id, event_code) WHERE paused_at IS NULL');
        $this->addSql('CREATE TABLE communication_workflow_event_jobs (
            id VARCHAR(36) NOT NULL PRIMARY KEY,
            draft_id VARCHAR(36) NOT NULL REFERENCES communication_workflow_event_publications (draft_id) ON DELETE CASCADE,
            team_id VARCHAR(36) NOT NULL,
            generation VARCHAR(36) NOT NULL,
            recipient_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            recipient_membership_id VARCHAR(36) NOT NULL,
            recorded_at TIMESTAMPTZ NOT NULL,
            claimed_at TIMESTAMPTZ NULL,
            outcome VARCHAR(32) NULL
        )');
        $this->addSql('CREATE INDEX workflow_event_pending ON communication_workflow_event_jobs (recorded_at, id) WHERE claimed_at IS NULL');
        $this->addSql("CREATE TABLE communication_workflow_event_daily_limit (
            recipient_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            local_day DATE NOT NULL,
            channel VARCHAR(4) NOT NULL CHECK (channel IN ('sms', 'push')),
            deliveries INT NOT NULL,
            PRIMARY KEY (recipient_id, local_day, channel)
        )");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE communication_workflow_event_daily_limit');
        $this->addSql('DROP TABLE communication_workflow_event_jobs');
        $this->addSql('DROP TABLE communication_workflow_event_publications');
    }
}
