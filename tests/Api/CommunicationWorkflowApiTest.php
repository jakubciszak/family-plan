<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\ValueObject\Role;

final class CommunicationWorkflowApiTest extends ApiTestCase
{
    public function testDraftsStayWithinGroupAndPreviewNeverActivatesThem(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Workflow group']), 201)['id'];
        $other = $this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Other workflow group']), 201)['id'];
        $path = '/api/teams/' . $team . '/communication-workflows';
        $otherPath = '/api/teams/' . $other . '/communication-workflows';
        $member = $this->authenticate(Role::USER);
        static::getContainer()->get(TeamMembershipRepositoryInterface::class)->join(Uuid::fromString($team), $member->id(), TeamRole::member());

        $definition = [
            'name' => 'Streak check', 'trigger' => ['type' => 'schedule', 'at' => '17:00'],
            'segment' => 'no_task_completed_today', 'action' => ['channel' => 'sms', 'message' => 'You can finish a task today.'],
        ];

        self::assertSame(403, $this->postJson($path, ['definition' => $definition])->getStatusCode());
        $super = $this->authenticate(Role::ADMIN);
        self::assertSame(403, $this->postJson($path . '/preview', ['definition' => $definition])->getStatusCode());
        $this->loginAs($admin);
        $listing = $this->getJson($path);
        self::assertSame([], $listing['drafts']);
        self::assertSame($listing['catalog']['events'], array_merge(...array_values($listing['catalog']['eventGroups'])));
        self::assertContains('task_execution.taken', $listing['catalog']['eventGroups']['tasks']);
        self::assertContains('allowance.payout_confirmed', $listing['catalog']['eventGroups']['money']);
        self::assertContains('user.logged_in', $listing['catalog']['eventGroups']['people']);
        $sample = ['active' => true, 'completedToday' => 0, 'streakAtRisk' => true];
        $preview = $this->assertJsonResponse($this->postJson($path . '/preview', ['definition' => $definition, 'sample' => $sample]));
        self::assertSame('preview_only', $preview['steps'][2]['result']);
        self::assertSame($definition['action'], $preview['message']);
        $sample['completedToday'] = 1;
        $preview = $this->assertJsonResponse($this->postJson($path . '/preview', ['definition' => $definition, 'sample' => $sample]));
        self::assertSame('skipped', $preview['steps'][2]['result']);
        self::assertNull($preview['message']);
        self::assertSame([], $this->getJson($path)['drafts'], 'Preview persists nothing');

        $invalid = $definition;
        $invalid['trigger'] = ['type' => 'event', 'event' => 'unknown'];
        self::assertSame(422, $this->postJson($path, ['definition' => $invalid])->getStatusCode());

        $saved = $this->assertJsonResponse($this->postJson($path, ['definition' => $definition]), 201);
        self::assertSame('Europe/Warsaw', $saved['definition']['trigger']['timezone']);
        self::assertSame(1, $saved['revision']);
        self::assertSame([], $this->getJson($otherPath)['drafts']);
        $definition['name'] = 'Changed';
        $body = ['definition' => $definition, 'revision' => 1];
        self::assertSame(409, $this->putJson($otherPath . '/' . $saved['id'], $body)->getStatusCode());
        $updated = $this->assertJsonResponse($this->putJson($path . '/' . $saved['id'], $body));
        self::assertSame(2, $updated['revision']);
        self::assertSame(409, $this->putJson($path . '/' . $saved['id'], $body)->getStatusCode());
        self::assertSame('Changed', $this->getJson($path)['drafts'][0]['definition']['name']);
    }
    public function testGraphPersistsCoordinatesAndTraversesOnlyConnectedBranch(): void
    {
        $this->authenticate(Role::USER);
        $team = $this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Canvas group']), 201)['id'];
        $path = '/api/teams/' . $team . '/communication-workflows';
        $node = static fn (string $id, string $kind, string $value, int $x): array => [
            'id' => $id, 'kind' => $kind, 'value' => $value, 'position' => ['x' => $x, 'y' => 80],
        ];
        $edge = static fn (string $from, string $port, string $to): array => compact('from', 'port', 'to');
        $definition = ['name' => 'Branching workflow', 'graph' => [
            'nodes' => [
                $node('start', 'event', 'points.awarded', 20),
                $node('filter', 'segment', 'streak_at_risk', 245),
                $node('sms', 'sms', 'Finish a task today.', 450),
                $node('push', 'push', 'Keep it up!', 463),
                $node('end', 'end', '', 680),
            ],
            'edges' => [
                $edge('start', 'next', 'filter'), $edge('filter', 'yes', 'sms'),
                $edge('filter', 'no', 'push'), $edge('push', 'next', 'end'),
            ],
        ]];
        $saved = $this->assertJsonResponse($this->postJson($path, ['definition' => $definition]), 201);
        self::assertEquals($definition, $saved['definition']);
        self::assertSame(463, $this->getJson($path)['drafts'][0]['definition']['graph']['nodes'][3]['position']['x']);
        $sample = ['active' => true, 'streakAtRisk' => true, 'completedToday' => 0];
        $matched = $this->assertJsonResponse($this->postJson($path . '/preview', compact('definition', 'sample')));
        self::assertSame([['channel' => 'sms', 'message' => 'Finish a task today.']], $matched['messages']);
        self::assertSame(['start', 'filter', 'sms'], array_column($matched['steps'], 'node'));
        $sample['streakAtRisk'] = false;
        $notMatched = $this->assertJsonResponse($this->postJson($path . '/preview', compact('definition', 'sample')));
        self::assertSame([['channel' => 'push', 'message' => 'Keep it up!']], $notMatched['messages']);
        self::assertSame(['start', 'filter', 'push', 'end'], array_column($notMatched['steps'], 'node'));

        $invalid = $definition;
        $invalid['graph']['edges'][] = $edge('sms', 'next', 'filter');
        self::assertSame(422, $this->postJson($path, ['definition' => $invalid])->getStatusCode(), 'No cycles');
        $invalid = $definition;
        $invalid['graph']['edges'][] = $edge('filter', 'yes', 'push');
        self::assertSame(422, $this->postJson($path, ['definition' => $invalid])->getStatusCode(), 'One edge per output');
        $invalid = $definition;
        $invalid['graph']['edges'][] = $edge('sms', 'next', 'missing');
        self::assertSame(422, $this->postJson($path, ['definition' => $invalid])->getStatusCode(), 'No dangling edges');
    }
    public function testPublicationIsExplicitScopedVersionedAndPausable(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Live workflow group']), 201)['id'];
        $other = $this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Other workflow group']), 201)['id'];
        $path = '/api/teams/' . $team . '/communication-workflows';
        $node = static fn (string $id, string $kind, string $value): array => compact('id', 'kind', 'value') + ['position' => ['x' => 80, 'y' => 80]];
        $edge = static fn (string $from, string $port, string $to): array => compact('from', 'port', 'to');
        $definition = ['name' => 'Streak workflow', 'graph' => [
            'nodes' => [
                $node('start', 'schedule', '17:00'), $node('segment', 'segment', 'streak_at_risk'),
                $node('sms', 'sms', 'Your streak is at risk.'), $node('end', 'end', ''),
            ],
            'edges' => [$edge('start', 'next', 'segment'), $edge('segment', 'yes', 'sms'), $edge('segment', 'no', 'end')],
        ]];
        $draft = $this->assertJsonResponse($this->postJson($path, compact('definition')), 201);
        $id = $draft['id'];
        self::assertSame([], $this->getJson($path)['publications']);
        self::assertSame(409, $this->postJson($path . '/' . $id . '/publish', ['revision' => 2])->getStatusCode());
        self::assertSame(409, $this->postJson('/api/teams/' . $other . '/communication-workflows/' . $id . '/publish', ['revision' => 1])->getStatusCode());
        $this->authenticate(Role::ADMIN);
        self::assertSame(403, $this->postJson($path . '/' . $id . '/publish', ['revision' => 1])->getStatusCode());
        $this->loginAs($admin);
        $published = $this->assertJsonResponse($this->postJson($path . '/' . $id . '/publish', ['revision' => 1]));
        self::assertTrue($published['active']);
        self::assertSame($published, $this->assertJsonResponse($this->postJson($path . '/' . $id . '/publish', ['revision' => 1])));
        self::assertSame($published, $this->getJson($path)['publications'][$id]);
        $duplicate = $this->assertJsonResponse($this->postJson($path, compact('definition')), 201);
        self::assertSame(409, $this->postJson($path . '/' . $duplicate['id'] . '/publish', ['revision' => 1])->getStatusCode());
        $definition['graph']['nodes'][2]['kind'] = 'push';
        $updated = $this->assertJsonResponse($this->putJson($path . '/' . $id, ['definition' => $definition, 'revision' => 1]));
        self::assertSame(2, $updated['revision']);
        self::assertSame(422, $this->postJson($path . '/' . $id . '/publish', ['revision' => 2])->getStatusCode());
        self::assertSame($published, $this->getJson($path)['publications'][$id]);
        $paused = $this->assertJsonResponse($this->postJson($path . '/' . $id . '/pause', ['generation' => $published['generation']]));
        self::assertFalse($paused['active']);
        self::assertTrue($this->assertJsonResponse($this->postJson($path . '/' . $duplicate['id'] . '/publish', ['revision' => 1]))['active']);
    }
}
