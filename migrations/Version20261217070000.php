<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the issuing group and administrator for manual point deductions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE points_entries ADD issuing_team_id UUID DEFAULT NULL, ADD recorded_by UUID DEFAULT NULL');
        $this->addSql("ALTER TABLE points_entries ADD CONSTRAINT chk_manual_point_deduction CHECK (source <> 'manual_deduction' OR (issuing_team_id IS NOT NULL AND recorded_by IS NOT NULL AND amount BETWEEN -10000 AND -1 AND btrim(description) <> ''))");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne("SELECT COUNT(*) FROM points_entries WHERE source = 'manual_deduction'") > 0, 'Cannot remove audit metadata from booked deductions');
        $this->addSql('ALTER TABLE points_entries DROP CONSTRAINT chk_manual_point_deduction, DROP issuing_team_id, DROP recorded_by');
    }
}
