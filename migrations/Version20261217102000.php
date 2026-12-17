<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217102000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember which group an allowance payout belongs to, without attributing historical payouts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE allowance_payouts ADD team_id UUID DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE allowance_payouts DROP team_id');
    }
}
