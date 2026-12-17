<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Infrastructure\Persistence;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Shared\Domain\ValueObject\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class SmsReminderStore
{
    public function __construct(private Connection $db, private ?WorkflowPeopleEvents $workflowEvents = null)
    {
    }

    public function forTeam(Uuid $team): array
    {
        return $this->db->fetchAllAssociative('SELECT event, send_at, enabled, message FROM sms_reminder_rules WHERE team_id = ?', [$team->value()]);
    }

    public function enabled(): array
    {
        return $this->db->fetchAllAssociative('SELECT team_id, owner_id, event, send_at, message FROM sms_reminder_rules WHERE enabled = TRUE ORDER BY send_at, team_id, event');
    }

    public function save(Uuid $team, Uuid $owner, string $event, string $time, bool $enabled, string $message): void
    {
        WorkflowPeopleEvents::during($this->workflowEvents, function () use ($team, $owner, $event, $time, $enabled, $message): void {
            $changed = $this->db->executeStatement(
                'INSERT INTO sms_reminder_rules (team_id, owner_id, event, send_at, enabled, message) VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT (team_id, event) DO UPDATE SET owner_id=EXCLUDED.owner_id, send_at=EXCLUDED.send_at, enabled=EXCLUDED.enabled, message=EXCLUDED.message
                 WHERE sms_reminder_rules.owner_id <> EXCLUDED.owner_id OR sms_reminder_rules.send_at <> EXCLUDED.send_at
                    OR sms_reminder_rules.enabled <> EXCLUDED.enabled OR sms_reminder_rules.message <> EXCLUDED.message',
                [$team->value(), $owner->value(), $event, $time, $enabled, $message],
                [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING],
            );
            if ($changed === 1) {
                $this->workflowEvents?->forMember('sms.reminder_changed', $team, $owner);
            }
        });
    }

    public function claim(Uuid $team, Uuid $user, string $event, string $day): bool
    {
        return $this->db->executeStatement(
            'INSERT INTO sms_reminder_attempts (team_id, user_id, event, local_day, outcome, recorded_at)
             VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP) ON CONFLICT DO NOTHING',
            [$team->value(), $user->value(), $event, $day, 'attempting'],
        ) === 1;
    }

    public function outcome(Uuid $team, Uuid $user, string $event, string $day, string $outcome): void
    {
        $this->db->executeStatement(
            'UPDATE sms_reminder_attempts SET outcome = ? WHERE team_id = ? AND user_id = ? AND event = ? AND local_day = ?',
            [$outcome, $team->value(), $user->value(), $event, $day],
        );
    }

    public function purgeBefore(string $day): void
    {
        $this->db->executeStatement('DELETE FROM sms_reminder_attempts WHERE local_day < ?', [$day]);
    }
}
