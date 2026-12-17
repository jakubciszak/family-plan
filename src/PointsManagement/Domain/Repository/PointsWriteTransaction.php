<?php

declare(strict_types=1);

namespace App\PointsManagement\Domain\Repository;

use App\Shared\Domain\ValueObject\Uuid;

interface PointsWriteTransaction
{
    /** Serialize all ledger writes for the same wallet, including its creation. */
    public function forUser(Uuid $user, callable $write): mixed;
}
