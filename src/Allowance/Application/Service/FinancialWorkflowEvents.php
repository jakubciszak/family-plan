<?php

declare(strict_types=1);

namespace App\Allowance\Application\Service;

use App\Notifications\Communication\Infrastructure\Persistence\WorkflowEventOutbox;
use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;

final readonly class FinancialWorkflowEvents
{
    public function __construct(private Connection $db, private WorkflowEventOutbox $outbox)
    {
    }

    /** Wrap only the booking and append, never external workflow delivery. */
    public static function atomic(?self $events, callable $operation): void
    {
        if ($events === null) {
            $operation();
            return;
        }

        $events->db->transactional($operation);
    }

    public function recordPrivate(string $code, Uuid $owner): void
    {
        $this->outbox->recordForOwner($code, $owner);
    }

    public function record(string $code, ?Uuid $team, Uuid $recipient): void
    {
        if ($team !== null) {
            $this->outbox->record($code, $team, $recipient);
        }
    }
}
