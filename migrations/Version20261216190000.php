<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Independent published workflow revisions for scheduled SMS';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE communication_workflow_drafts ADD CONSTRAINT workflow_draft_team_id_unique UNIQUE (team_id, id)');
        $this->addSql("CREATE TABLE communication_workflow_publications (
            draft_id VARCHAR(36) NOT NULL PRIMARY KEY,
            team_id VARCHAR(36) NOT NULL,
            owner_id VARCHAR(36) NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            generation VARCHAR(36) NOT NULL,
            revision INT NOT NULL,
            event VARCHAR(32) NOT NULL CHECK (event IN ('open_chores', 'available_task', 'streak_at_risk')),
            send_at VARCHAR(5) NOT NULL,
            message VARCHAR(160) NOT NULL,
            published_at TIMESTAMPTZ NOT NULL,
            paused_at TIMESTAMPTZ NULL,
            FOREIGN KEY (team_id, draft_id) REFERENCES communication_workflow_drafts (team_id, id) ON DELETE CASCADE
        )");
        $this->addSql('CREATE UNIQUE INDEX workflow_publication_one_active_kind_per_team ON communication_workflow_publications (team_id, event) WHERE paused_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE communication_workflow_publications');
        $this->addSql('ALTER TABLE communication_workflow_drafts DROP CONSTRAINT workflow_draft_team_id_unique');
    }
}
