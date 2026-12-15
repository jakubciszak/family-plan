<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Infrastructure\Persistence;

use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;

final readonly class ManualSmsCooldownStore
{
    public const SECONDS = 60;

    public function __construct(private Connection $connection)
    {
    }

    /** Claim before I/O, even if the provider subsequently gives an ambiguous answer. */
    public function reserve(Uuid $sender): bool
    {
        return $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO sms_manual_cooldowns (sender_id, eligible_at)
                VALUES (:sender, CURRENT_TIMESTAMP + make_interval(secs => :seconds))
                ON CONFLICT (sender_id) DO UPDATE SET eligible_at = EXCLUDED.eligible_at
                WHERE sms_manual_cooldowns.eligible_at <= CURRENT_TIMESTAMP
                SQL,
            ['sender' => $sender->value(), 'seconds' => self::SECONDS],
        ) === 1;
    }
}
