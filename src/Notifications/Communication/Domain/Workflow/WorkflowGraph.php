<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Workflow;

/** Editable and simulated only. No transport or real recipients. */
final class WorkflowGraph
{
    private const MAX_NODES = 24;
    private const PORTS = ['schedule' => ['next'], 'event' => ['next'],
        'segment' => ['yes', 'no'], 'sms' => ['next'], 'push' => ['next'], 'end' => []];

    public static function parse(mixed $graph): array
    {
        if (!is_array($graph) || !is_array($nodes = $graph['nodes'] ?? null)
            || !is_array($edges = $graph['edges'] ?? null) || !array_is_list($nodes) || !array_is_list($edges)
            || count($nodes) > self::MAX_NODES || count($edges) > self::MAX_NODES * 2) {
            throw new \InvalidArgumentException('Invalid graph.');
        }
        $parsed = [];
        $starts = 0;
        foreach ($nodes as $node) {
            $id = $node['id'] ?? null;
            $kind = $node['kind'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $id)
                || isset($parsed[$id]) || !is_string($kind) || !isset(self::PORTS[$kind])) {
                throw new \InvalidArgumentException('Invalid block.');
            }
            if (in_array($kind, ['schedule', 'event'], true) && ++$starts > 1) {
                throw new \InvalidArgumentException('Only one start is allowed.');
            }
            $position = [];
            foreach (['x', 'y'] as $axis) {
                $coord = $node['position'][$axis] ?? null;
                if ((!is_int($coord) && !is_float($coord)) || !is_finite($coord) || abs($coord) > 16000) {
                    throw new \InvalidArgumentException('Invalid position.');
                }
                $position[$axis] = round($coord, 1);
            }
            $value = $node['value'] ?? null;
            if (!is_string($value) || match ($kind) {
                'schedule' => !preg_match('/^(?:0[89]|1[0-9]|2[01]):[0-5][0-9]$/D', $value),
                'event' => !in_array($value, WorkflowDraft::EVENTS, true),
                'segment' => !in_array($value, WorkflowDraft::SEGMENTS, true),
                'sms', 'push' => mb_strlen($value) > 160 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value),
                'end' => $value !== '',
            }) {
                throw new \InvalidArgumentException('Invalid block value.');
            }
            $parsed[$id] = compact('id', 'kind', 'position', 'value');
        }
        $links = [];
        $outgoing = [];
        foreach ($edges as $edge) {
            $from = $edge['from'] ?? null;
            $to = $edge['to'] ?? null;
            $port = $edge['port'] ?? null;
            if (!is_string($from) || !is_string($to) || !isset($parsed[$from], $parsed[$to])
                || !in_array($port, self::PORTS[$parsed[$from]['kind']], true) || isset($outgoing[$from][$port])
                || in_array($parsed[$to]['kind'], ['schedule', 'event'], true)) {
                throw new \InvalidArgumentException('Invalid connection.');
            }
            $outgoing[$from][$port] = $to;
            $links[] = compact('from', 'port', 'to');
        }
        $active = [];
        $finished = [];
        $visit = static function (string $id) use (&$visit, &$active, &$finished, $outgoing): void {
            if (isset($active[$id])) {
                throw new \InvalidArgumentException('Workflow cycles are not allowed.');
            }
            if (isset($finished[$id])) {
                return;
            }
            $active[$id] = true;
            foreach ($outgoing[$id] ?? [] as $next) {
                $visit($next);
            }
            unset($active[$id]);
            $finished[$id] = true;
        };
        foreach (array_keys($parsed) as $id) {
            $visit($id);
        }

        return ['nodes' => array_values($parsed), 'edges' => $links];
    }

    public static function preview(array $graph, bool $active, int $completedToday, bool $risk, bool $chores, bool $available): array
    {
        $nodes = array_column($graph['nodes'], null, 'id');
        $next = [];
        foreach ($graph['edges'] as $edge) {
            $next[$edge['from']][$edge['port']] = $edge['to'];
        }
        $cursor = null;
        foreach ($nodes as $id => $node) {
            if (in_array($node['kind'], ['schedule', 'event'], true)) {
                $cursor = $id;
                break;
            }
        }
        if ($cursor === null || !isset($next[$cursor]['next'])) {
            throw new \InvalidArgumentException('Connect a start block to simulate.');
        }
        $steps = [];
        $messages = [];
        while ($cursor !== null) {
            $node = $nodes[$cursor];
            $port = 'next';
            $result = 'simulated';
            switch ($node['kind']) {
                case 'segment':
                    $matches = WorkflowDraft::matches($node['value'], $active, $completedToday, $risk, $chores, $available);
                    $result = $matches ? 'matched' : 'skipped';
                    $port = $matches ? 'yes' : 'no';
                    break;
                case 'sms':
                case 'push':
                    $message = trim($node['value']);
                    if ($message === '') {
                        throw new \InvalidArgumentException('Add message content before simulating.');
                    }
                    $result = 'preview_only';
                    $messages[] = ['channel' => $node['kind'], 'message' => $message];
                    break;
                case 'end':
                    $result = 'ended';
                    break;
            }
            $steps[] = ['node' => $cursor, 'result' => $result];
            $cursor = $next[$cursor][$port] ?? null;
        }

        return ['steps' => $steps, 'messages' => $messages];
    }
}
