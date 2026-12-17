<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Infrastructure\Persistence;

use App\Notifications\Communication\Domain\Workflow\WorkflowEventCatalog;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final readonly class WorkflowEventOutbox
{
    public function __construct(private Connection $db, private ClockInterface $clock)
    {
    }

    public function record(string $code, Uuid $team, Uuid $recipient, ?Uuid $excludedDraft = null): void
    {
        if (!WorkflowEventCatalog::contains($code) || !$this->db->isTransactionActive()) {
            throw new \LogicException('Record workflow events in the same transaction as the domain operation.');
        }
        if (!$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // Hosted workflow tables are managed by the PostgreSQL deployment migrations.
            return;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $sql = 'INSERT INTO communication_workflow_event_jobs (id, draft_id, team_id, generation, recipient_id, recorded_at)
                SELECT ?, draft_id, team_id, generation, ?, ? FROM communication_workflow_event_publications
                WHERE team_id=? AND event_code=? AND paused_at IS NULL AND published_at<=?';
        $parameters = [Uuid::generate()->value(), $recipient->value(), $now, $team->value(), $code, $now];
        if ($excludedDraft !== null) {
            $sql .= ' AND draft_id<>?';
            $parameters[] = $excludedDraft->value();
        }
        $this->db->executeStatement($sql, $parameters);
    }

    /** Personal account or wallet activity may only trigger the owner's own notification. */
    public function recordForOwner(string $code, Uuid $owner): void
    {
        if (!WorkflowEventCatalog::contains($code) || !$this->db->isTransactionActive()) {
            throw new \LogicException('Record private workflow events in the same transaction as the domain operation.');
        }
        if (!$this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $this->db->executeStatement(
            'INSERT INTO communication_workflow_event_jobs (id, draft_id, team_id, generation, recipient_id, recorded_at)
             SELECT ?, draft_id, team_id, generation, owner_id, ? FROM communication_workflow_event_publications
             WHERE owner_id=? AND event_code=? AND paused_at IS NULL AND published_at<=?
             ORDER BY published_at, draft_id LIMIT 1',
            [Uuid::generate()->value(), $now, $owner->value(), $code, $now],
        );
    }

    public function pending(DateTimeImmutable $now): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id FROM communication_workflow_event_jobs
             WHERE claimed_at IS NULL AND recorded_at >= ? ORDER BY recorded_at, id LIMIT 200',
            [$now->modify('-15 minutes')->format('Y-m-d H:i:s.uP')],
        );
    }

    public function claim(string $id, DateTimeImmutable $now): ?array
    {
        return $this->db->transactional(function () use ($id, $now): ?array {
            $job = $this->db->fetchAssociative(
                'SELECT * FROM communication_workflow_event_jobs WHERE id=? AND claimed_at IS NULL AND recorded_at>=?',
                [$id, $now->modify('-15 minutes')->format('Y-m-d H:i:s.uP')],
            );
            if ($job === false) {
                return null;
            }

            // Match the publisher's lock order (publication, then dependent rows).
            $publication = $this->db->fetchAssociative(
                'SELECT definition, owner_id FROM communication_workflow_event_publications
                 WHERE draft_id=? AND team_id=? AND generation=? AND paused_at IS NULL FOR SHARE',
                [$job['draft_id'], $job['team_id'], $job['generation']],
            );
            if ($this->db->executeStatement(
                'UPDATE communication_workflow_event_jobs SET claimed_at=?, outcome=? WHERE id=? AND claimed_at IS NULL',
                [$now->format('Y-m-d H:i:s.uP'), $publication === false ? 'superseded' : null, $id],
            ) !== 1 || $publication === false) {
                return null;
            }

            return $job + $publication;
        });
    }

    public function finish(string $id, string $outcome): void
    {
        $this->db->executeStatement('UPDATE communication_workflow_event_jobs SET outcome=? WHERE id=? AND claimed_at IS NOT NULL', [$outcome, $id]);
    }

    public function claimSmsBudget(Uuid $recipient, string $day): bool
    {
        return $this->db->fetchOne(
            'INSERT INTO communication_workflow_event_daily_limit (recipient_id, local_day, deliveries) VALUES (?, ?, 1)
             ON CONFLICT (recipient_id, local_day) DO UPDATE SET deliveries=communication_workflow_event_daily_limit.deliveries+1
             WHERE communication_workflow_event_daily_limit.deliveries<12 RETURNING deliveries',
            [$recipient->value(), $day],
        ) !== false;
    }

    public function purge(DateTimeImmutable $now): void
    {
        $this->db->executeStatement('DELETE FROM communication_workflow_event_jobs WHERE recorded_at<?', [$now->modify('-7 days')->format('Y-m-d H:i:s.uP')]);
        $this->db->executeStatement('DELETE FROM communication_workflow_event_daily_limit WHERE local_day<?', [$now->modify('-7 days')->format('Y-m-d')]);
    }
}
