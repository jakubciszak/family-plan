<?php

declare(strict_types=1);

namespace App\PointsManagement\Infrastructure\Persistence;

use App\PointsManagement\Domain\Repository\PointsWriteTransaction;
use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

final readonly class DoctrinePointsWriteTransaction implements PointsWriteTransaction
{
    public function __construct(private Connection $db)
    {
    }

    public function forUser(Uuid $user, callable $write): mixed
    {
        return $this->db->transactional(function () use ($user, $write): mixed {
            $platform = $this->db->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['points-ledger:' . $user->value()]);
            } elseif ($platform instanceof SQLitePlatform) {
                // Start a SQLite write transaction before reading the ledger, without touching any rows.
                $this->db->executeStatement('UPDATE points_accounts SET id = id WHERE 0');
            } else {
                throw new \LogicException('The database platform cannot serialize points ledger writes.');
            }

            return $write();
        });
    }
}
