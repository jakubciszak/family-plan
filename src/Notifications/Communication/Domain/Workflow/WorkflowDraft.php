<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Workflow;

final class WorkflowDraft
{
    public const EVENTS = ['task_execution.completed', 'points.awarded'];
    public const SEGMENTS = ['active_members', 'no_task_completed_today', 'streak_at_risk', 'open_chores', 'available_task'];

    /**
     * A linear definition with one decision: a non-matching segment ends the run.
     * This draft cannot be handed to any delivery transport.
     */
    public static function parse(array $input): array
    {
        $name = self::shortText($input['name'] ?? null, 80);
        if (array_key_exists('graph', $input)) {
            return ['name' => $name, 'graph' => WorkflowGraph::parse($input['graph'])];
        }
        $trigger = $input['trigger'] ?? null;
        $segment = $input['segment'] ?? null;
        $action = $input['action'] ?? null;
        if (!is_array($trigger) || !in_array($segment, self::SEGMENTS, true) || !is_array($action)) {
            throw new \InvalidArgumentException('Choose a trigger, segment and action.');
        }

        $start = match ($trigger['type'] ?? null) {
            'event' => in_array($trigger['event'] ?? null, self::EVENTS, true)
                ? ['type' => 'event', 'event' => $trigger['event']] : null,
            'schedule' => is_string($trigger['at'] ?? null) && preg_match('/^(?:0[89]|1[0-9]|2[01]):[0-5][0-9]$/D', $trigger['at'])
                ? ['type' => 'schedule', 'at' => $trigger['at'], 'timezone' => 'Europe/Warsaw'] : null,
            default => null,
        };
        $channel = $action['channel'] ?? null;

        if ($start === null || !in_array($channel, ['sms', 'push'], true)) {
            throw new \InvalidArgumentException('Invalid trigger or channel.');
        }

        return ['name' => $name, 'trigger' => $start, 'segment' => $segment,
            'action' => ['channel' => $channel, 'message' => self::shortText($action['message'] ?? null, 160)]];
    }

    public static function preview(array $draft, array $sample): array
    {
        $active = $sample['active'] ?? null;
        $completed = $sample['completedToday'] ?? null;
        $risk = $sample['streakAtRisk'] ?? null;
        $chores = $sample['openChores'] ?? false;
        $available = $sample['availableTask'] ?? false;
        if (!is_bool($chores) || !is_bool($available) || !is_bool($active) || !is_int($completed) || $completed < 0 || !is_bool($risk)) {
            throw new \InvalidArgumentException('Invalid sample facts.');
        }
        if (isset($draft['graph'])) {
            return WorkflowGraph::preview($draft['graph'], $active, $completed, $risk, $chores, $available);
        }
        $matches = self::matches($draft['segment'], $active, $completed, $risk, $chores, $available);

        return [
            'steps' => [
                ['node' => 'trigger', 'result' => 'simulated'],
                ['node' => 'segment', 'result' => $matches ? 'matched' : 'skipped'],
                ['node' => 'action', 'result' => $matches ? 'preview_only' : 'skipped'],
            ],
            'message' => $matches ? $draft['action'] : null,
        ];
    }

    public static function matches(string $segment, bool $active, int $completed, bool $risk, bool $chores, bool $available): bool
    {
        return $active && match ($segment) {
            'active_members' => true,
            'no_task_completed_today' => $completed === 0,
            'streak_at_risk' => $completed === 0 && $risk,
            'open_chores' => $chores,
            'available_task' => $completed === 0 && $available,
        };
    }

    private static function shortText(mixed $value, int $maxLength): string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > $maxLength
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException('Invalid text.');
        }

        return trim($value);
    }
}
