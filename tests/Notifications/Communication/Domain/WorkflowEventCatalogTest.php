<?php

declare(strict_types=1);

namespace App\Tests\Notifications\Communication\Domain;

use App\Notifications\Communication\Domain\Workflow\EventWorkflow;
use App\Notifications\Communication\Domain\Workflow\WorkflowDraft;
use App\Notifications\Communication\Domain\Workflow\WorkflowEventCatalog;
use PHPUnit\Framework\TestCase;

final class WorkflowEventCatalogTest extends TestCase
{
    public function testCatalogHasUniqueValidatedTriggersAndLabelsInBothLanguages(): void
    {
        $groups = WorkflowEventCatalog::groups();
        $events = WorkflowEventCatalog::events();
        self::assertSame($events, array_merge(...array_values($groups)));
        self::assertCount(count($events), array_unique($events));
        self::assertEqualsCanonicalizing($events, WorkflowEventCatalog::liveEvents());
        foreach (['task_execution.completed', 'task_execution.taken', 'points.awarded', 'allowance.payout_confirmed', 'user.logged_in'] as $required) {
            self::assertContains($required, $events);
        }
        foreach (['pl', 'en'] as $locale) {
            $file = dirname(__DIR__, 4) . '/frontend/src/i18n/locales/' . $locale . '.json';
            $labels = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['communicationWorkflows'];
            self::assertSame(array_keys($groups), array_keys($labels['eventGroups']));
            self::assertSame(array_map(static fn (string $id): string => str_replace('.', '_', $id), $events), array_keys($labels['events']));
            foreach (array_merge($labels['eventGroups'], $labels['events']) as $label) {
                self::assertNotSame('', trim($label));
            }
        }

        foreach ($events as $event) {
            $draft = WorkflowDraft::parse(['name' => 'Event workflow', 'trigger' => ['type' => 'event', 'event' => $event],
                'segment' => 'active_members', 'action' => ['channel' => 'sms', 'message' => 'Test message']]);
            self::assertSame($event, $draft['trigger']['event']);
        }
        self::assertFalse(WorkflowEventCatalog::contains('jwt.refreshed'));
        self::assertFalse(WorkflowEventCatalog::contains(['user.logged_in']));
    }

    public function testEventCanBeSimulatedAndCompiledForLiveDelivery(): void
    {
        $draft = WorkflowDraft::parse(['name' => 'Payout workflow', 'graph' => [
            'nodes' => [
                ['id' => 'start', 'kind' => 'event', 'value' => 'allowance.payout_confirmed', 'position' => ['x' => 10, 'y' => 10]],
                ['id' => 'notify', 'kind' => 'sms', 'value' => 'Payment confirmed.', 'position' => ['x' => 250, 'y' => 10]],
            ],
            'edges' => [['from' => 'start', 'port' => 'next', 'to' => 'notify']],
        ]]);
        $preview = WorkflowDraft::preview($draft, ['active' => true, 'completedToday' => 0, 'streakAtRisk' => false]);
        self::assertSame([['channel' => 'sms', 'message' => 'Payment confirmed.']], $preview['messages']);
        self::assertSame(['event' => 'allowance.payout_confirmed', 'definition' => $draft], EventWorkflow::compile($draft));
    }
}
