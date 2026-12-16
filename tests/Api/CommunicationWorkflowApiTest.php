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
        self::assertSame([], $this->getJson($path)['drafts']);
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
}
