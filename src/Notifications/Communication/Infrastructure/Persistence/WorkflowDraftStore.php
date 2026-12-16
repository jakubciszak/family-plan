<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Infrastructure\Persistence;

use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;

final readonly class WorkflowDraftStore
{
    public function __construct(private Connection $db)
    {
    }

    public function all(Uuid $team): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, revision, definition FROM communication_workflow_drafts WHERE team_id=? ORDER BY updated_at DESC, id',
            [$team->value()],
        );

        return array_map(static fn (array $row): array => [
            'id' => $row['id'], 'revision' => (int) $row['revision'],
            'definition' => json_decode($row['definition'], true, flags: JSON_THROW_ON_ERROR),
        ], $rows);
    }

    public function create(Uuid $team, array $draft): array
    {
        $id = Uuid::generate()->value();
        $this->db->insert('communication_workflow_drafts', [
            'id' => $id, 'team_id' => $team->value(), 'revision' => 1,
            'definition' => json_encode($draft, JSON_THROW_ON_ERROR),
        ]);

        return ['id' => $id, 'revision' => 1, 'definition' => $draft];
    }

    public function update(Uuid $team, Uuid $id, int $revision, array $draft): ?array
    {
        $result = $this->db->executeStatement(
            'UPDATE communication_workflow_drafts SET definition=?, revision=revision+1, updated_at=CURRENT_TIMESTAMP
            WHERE team_id=? AND id=? AND revision=?',
            [json_encode($draft, JSON_THROW_ON_ERROR), $team->value(), $id->value(), $revision],
        );

        return $result === 1 ? ['id' => $id->value(), 'revision' => $revision + 1, 'definition' => $draft] : null;
    }
}
