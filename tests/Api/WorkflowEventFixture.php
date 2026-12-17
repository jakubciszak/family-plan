<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;

final class WorkflowEventFixture
{
    /** Install a publication independently of the editor, to test the mutation boundary. */
    public static function publish(Connection $db, string $team, Uuid $owner, string $event): string
    {
        $draft = Uuid::generate()->value();
        $generation = Uuid::generate()->value();
        $definition = json_encode([
            'name' => 'Mutation boundary fixture',
            'trigger' => ['type' => 'event', 'event' => $event],
            'segment' => 'active_members',
            'action' => ['channel' => 'sms', 'message' => 'Test workflow message.'],
        ], JSON_THROW_ON_ERROR);
        $db->insert('communication_workflow_drafts', [
            'id' => $draft,
            'team_id' => $team,
            'revision' => 1,
            'definition' => $definition,
        ]);
        $db->insert('communication_workflow_event_publications', [
            'draft_id' => $draft,
            'team_id' => $team,
            'owner_id' => $owner->value(),
            'generation' => $generation,
            'revision' => 1,
            'event_code' => $event,
            'definition' => $definition,
            'published_at' => '2025-01-01 00:00:00Z',
        ]);

        return $draft;
    }

    /** @return list<string> */
    public static function recipients(Connection $db, string $draft): array
    {
        return $db->fetchFirstColumn(
            'SELECT recipient_id FROM communication_workflow_event_jobs WHERE draft_id = ? ORDER BY recorded_at, id',
            [$draft],
        );
    }
}
