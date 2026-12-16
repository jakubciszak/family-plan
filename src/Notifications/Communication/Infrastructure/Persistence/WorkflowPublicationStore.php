<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Infrastructure\Persistence;

use App\Notifications\Communication\Domain\Workflow\ScheduledWorkflow;
use App\Notifications\Communication\Domain\Workflow\WorkflowDraft;
use App\Shared\Domain\ValueObject\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class WorkflowPublicationStore
{
    public function __construct(private Connection $db)
    {
    }

    public function all(Uuid $team): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT draft_id, generation, revision, paused_at FROM communication_workflow_publications WHERE team_id=?',
            [$team->value()],
        );

        return array_column(array_map(self::publicState(...), $rows), null, 'draftId');
    }

    public function publish(Uuid $team, Uuid $draftId, Uuid $actor, int $revision, DateTimeImmutable $now): ?array
    {
        return $this->db->transactional(function () use ($team, $draftId, $actor, $revision, $now): ?array {
            $draft = $this->db->fetchAssociative(
                'SELECT definition FROM communication_workflow_drafts WHERE team_id=? AND id=? AND revision=? FOR UPDATE',
                [$team->value(), $draftId->value(), $revision],
            );
            if ($draft === false) {
                return null;
            }

            $previous = $this->db->fetchAssociative(
                'SELECT draft_id, generation, owner_id, revision, paused_at
                 FROM communication_workflow_publications WHERE team_id=? AND draft_id=? FOR UPDATE',
                [$team->value(), $draftId->value()],
            );
            if ($previous !== false && (int) $previous['revision'] === $revision
                && $previous['paused_at'] === null && $previous['owner_id'] === $actor->value()) {
                return self::publicState($previous);
            }

            $rule = ScheduledWorkflow::compile(WorkflowDraft::parse(json_decode($draft['definition'], true, flags: JSON_THROW_ON_ERROR)));
            $row = $this->db->fetchAssociative(
                'INSERT INTO communication_workflow_publications
                    (draft_id, team_id, owner_id, generation, revision, event, send_at, message, published_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (draft_id) DO UPDATE SET owner_id=EXCLUDED.owner_id, generation=EXCLUDED.generation,
                    revision=EXCLUDED.revision, event=EXCLUDED.event, send_at=EXCLUDED.send_at, message=EXCLUDED.message,
                    published_at=EXCLUDED.published_at, paused_at=NULL
                 RETURNING draft_id, generation, revision, paused_at',
                [$draftId->value(), $team->value(), $actor->value(), Uuid::generate()->value(), $revision, $rule['event'],
                    $rule['send_at'], $rule['message'], $now->format('Y-m-d H:i:s.uP')],
            );

            return self::publicState($row);
        });
    }

    public function pause(Uuid $team, Uuid $draftId, Uuid $generation, DateTimeImmutable $now): ?array
    {
        $row = $this->db->fetchAssociative(
            'UPDATE communication_workflow_publications SET paused_at=COALESCE(paused_at, ?)
             WHERE team_id=? AND draft_id=? AND generation=? RETURNING draft_id, generation, revision, paused_at',
            [$now->format('Y-m-d H:i:s.uP'), $team->value(), $draftId->value(), $generation->value()],
        );

        return $row === false ? null : self::publicState($row);
    }

    public function enabled(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT draft_id, team_id, owner_id, generation, event, send_at, message, published_at
             FROM communication_workflow_publications WHERE paused_at IS NULL ORDER BY send_at, team_id, event',
        );
    }

    public function claimIfCurrent(array $run, Uuid $user, string $day, SmsReminderStore $attempts): bool
    {
        return $this->db->transactional(function () use ($run, $user, $day, $attempts): bool {
            // Serialize pausing/republishing with the claim, not with the external HTTP request.
            $current = $this->db->fetchOne(
                'SELECT 1 FROM communication_workflow_publications
                 WHERE team_id=? AND draft_id=? AND generation=? AND paused_at IS NULL FOR SHARE',
                [$run['team_id'], $run['draft_id'], $run['generation']],
            );

            return $current !== false && $attempts->claim(Uuid::fromString($run['team_id']), $user, $run['event'], $day);
        });
    }

    private static function publicState(array $row): array
    {
        return [
            'draftId' => $row['draft_id'], 'generation' => $row['generation'], 'revision' => (int) $row['revision'],
            'active' => $row['paused_at'] === null,
        ];
    }
}
