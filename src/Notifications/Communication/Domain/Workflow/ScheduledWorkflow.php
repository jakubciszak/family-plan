<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Workflow;

use App\Notifications\Communication\Domain\ValueObject\SmsReminderEvent;

/** The live subset uses the same eligibility and reminder identity as the existing SMS scheduler. */
final class ScheduledWorkflow
{
    /** @return array{event: string, send_at: string, message: string} */
    public static function compile(array $draft): array
    {
        $graph = $draft['graph'] ?? null;
        if ($graph === null) {
            if ($draft['trigger']['type'] !== 'schedule' || $draft['action']['channel'] !== 'sms') {
                throw new \InvalidArgumentException('Unsupported live workflow.');
            }
            return self::rule($draft['trigger']['at'], $draft['segment'], $draft['action']['message']);
        }

        $nodes = array_column($graph['nodes'], null, 'kind');
        if (!isset($nodes['schedule'], $nodes['segment'], $nodes['sms'])
            || count($graph['nodes']) !== (isset($nodes['end']) ? 4 : 3)) {
            throw new \InvalidArgumentException('Unsupported live workflow.');
        }

        $expected = [
            $nodes['schedule']['id'] . ':next' => $nodes['segment']['id'],
            $nodes['segment']['id'] . ':yes' => $nodes['sms']['id'],
        ];
        if (isset($nodes['end'])) {
            $expected[$nodes['segment']['id'] . ':no'] = $nodes['end']['id'];
        }
        foreach ($graph['edges'] as $edge) {
            $key = $edge['from'] . ':' . $edge['port'];
            if (($expected[$key] ?? null) !== $edge['to']) {
                throw new \InvalidArgumentException('Unsupported live connections.');
            }
            unset($expected[$key]);
        }
        if ($expected !== []) {
            throw new \InvalidArgumentException('The live path is incomplete.');
        }

        return self::rule($nodes['schedule']['value'], $nodes['segment']['value'], $nodes['sms']['value']);
    }

    private static function rule(string $time, string $segment, string $message): array
    {
        $event = SmsReminderEvent::tryFrom($segment);
        $message = trim($message);
        if ($event === null || $message === '' || $message === '0') {
            throw new \InvalidArgumentException('Unsupported live segment or empty message.');
        }

        return ['event' => $event->value, 'send_at' => $time, 'message' => $message];
    }
}
