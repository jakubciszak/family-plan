<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216163000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Team-scoped, non-executable communication workflow drafts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE communication_workflow_drafts (
            id VARCHAR(36) NOT NULL PRIMARY KEY,
            team_id VARCHAR(36) NOT NULL REFERENCES teams (id) ON DELETE CASCADE,
            definition JSONB NOT NULL,
            revision INT NOT NULL,
            updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->addSql('CREATE INDEX idx_workflow_drafts_team ON communication_workflow_drafts (team_id, updated_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE communication_workflow_drafts');
    }
}
