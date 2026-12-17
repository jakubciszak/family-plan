<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Infrastructure\Persistence;

use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;

/** Add an event to the same committed transaction as a repository mutation. */
final readonly class WorkflowEventMutation
{
    public function __construct(private Connection $db, private WorkflowEventOutbox $outbox)
    {
    }

    /**
     * @template T
     * @param callable(): T $change
     * @param list<Uuid> $recipients
     * @return T
     */
    public function run(string $code, ?Uuid $team, array $recipients, callable $change): mixed
    {
        if ($team === null || $recipients === []) {
            return $change();
        }

        return $this->db->transactional(function () use ($team, $recipients, $change, $code): mixed {
            $result = $change();
            $seen = [];
            foreach ($recipients as $recipient) {
                if (!isset($seen[$recipient->value()])) {
                    $this->outbox->record($code, $team, $recipient);
                    $seen[$recipient->value()] = true;
                }
            }

            return $result;
        });
    }
}
