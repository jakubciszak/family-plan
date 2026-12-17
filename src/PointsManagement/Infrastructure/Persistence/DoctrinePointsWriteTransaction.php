<?php

declare(strict_types=1);

namespace App\PointsManagement\Infrastructure\Persistence;

use App\PointsManagement\Domain\Repository\PointsWriteTransaction;
use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;

final readonly class DoctrinePointsWriteTransaction implements PointsWriteTransaction
{
    public function __construct(private Connection $db)
    {
    }

    public function forUser(Uuid $user, callable $write): mixed
    {
        return $this->db->transactional(function () use ($user, $write): mixed {
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['points-ledger:' . $user->value()]);

            return $write();
        });
    }
}
