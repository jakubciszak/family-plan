<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Workflow;

/** Compiles the persisted definition, never a request-supplied recipient or event payload. */
final class EventWorkflow
{
    /** @return array{event: string, definition: array}|null Null means the workflow uses a schedule. */
    public static function compile(array $draft): ?array
    {
        if (!isset($draft['graph'])) {
            if ($draft['trigger']['type'] !== 'event') {
                return null;
            }

            self::assertMessage($draft['action']['message']);

            return ['event' => $draft['trigger']['event'], 'definition' => $draft];
        }

        $nodes = array_column($draft['graph']['nodes'], null, 'id');
        $starts = array_filter($nodes, static fn (array $node): bool => $node['kind'] === 'event');
        if ($starts === []) {
            return null;
        }
        $start = reset($starts);
        $next = [];
        foreach ($draft['graph']['edges'] as $edge) {
            $next[$edge['from']][$edge['port']] = $edge['to'];
        }
        if (!isset($next[$start['id']]['next'])) {
            throw new \InvalidArgumentException('Connect the event start block.');
        }
        $visited = [];
        $actions = 0;
        $states = [];
        $visit = static function (string $id, int $channels) use (&$visit, &$visited, &$actions, &$states, $nodes, $next): void {
            if (isset($states[$id][$channels])) {
                return;
            }
            $states[$id][$channels] = true;
            $visited[$id] = true;
            $node = $nodes[$id];
            if (in_array($node['kind'], ['sms', 'push'], true)) {
                $channel = $node['kind'] === 'sms' ? 1 : 2;
                if (($channels & $channel) !== 0) {
                    throw new \InvalidArgumentException('At most one notification per channel on each path.');
                }
                $channels |= $channel;
                self::assertMessage($node['value']);
                ++$actions;
            }
            if ($node['kind'] === 'segment' && ($next[$id] ?? []) === []) {
                throw new \InvalidArgumentException('Connect at least one branch of the segment.');
            }
            foreach ($next[$id] ?? [] as $target) {
                $visit($target, $channels);
            }
        };
        $visit($start['id'], 0);
        if (count($visited) !== count($nodes) || $actions === 0) {
            throw new \InvalidArgumentException('Connect all blocks and add at least one notification.');
        }

        return ['event' => $start['value'], 'definition' => $draft];
    }

    /** @return list<array{channel: string, message: string}> */
    public static function actions(array $draft, array $facts): array
    {
        $preview = WorkflowDraft::preview($draft, $facts);

        return $preview['messages'] ?? (isset($preview['message']) ? [$preview['message']] : []);
    }

    private static function assertMessage(string $message): void
    {
        if (trim($message) === '' || trim($message) === '0') {
            throw new \InvalidArgumentException('Add a notification message.');
        }
    }
}
