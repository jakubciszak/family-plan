<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Notifications\Communication\Infrastructure\Persistence\WorkflowEventOutbox;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\ValueObject\Role;
use Doctrine\DBAL\Connection;

final class EventWorkflowApiTest extends ApiTestCase
{
    public function testPublishedEventScopesRecipientAndRunsOnceWithoutReplayingHistory(): void
    {
        $admin = $this->authenticate(Role::USER);
        $first = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'First event group']), 201)['id']);
        $second = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Second event group']), 201)['id']);
        $member = $this->authenticate(Role::USER);
        $members = static::getContainer()->get(TeamMembershipRepositoryInterface::class);
        $members->join($first, $member->id(), TeamRole::member());
        $members->join($second, $member->id(), TeamRole::member());
        $this->loginAs($admin);

        $draft = [
            'name' => 'Payout notification', 'trigger' => ['type' => 'event', 'event' => 'allowance.payout_offered'],
            'segment' => 'active_members', 'action' => ['channel' => 'sms', 'message' => 'Confirm your payout.'],
        ];
        $a = $this->makeDraft($first, $draft);
        $b = $this->makeDraft($second, $draft);
        $this->record($first, $member->id());
        self::assertSame([], $this->jobs($first));

        $this->assertJsonResponse($this->postJson($a . '/publish', ['revision' => 1]));
        $this->assertJsonResponse($this->postJson($b . '/publish', ['revision' => 1]));
        self::assertSame([], $this->jobs($first), 'Publishing does not replay earlier events.');
        $this->record($first, $member->id(), rollback: true);
        self::assertSame([], $this->jobs($first), 'A rolled-back operation cannot queue a notification.');

        $this->record($first, $member->id());
        $jobs = $this->jobs($first);
        self::assertCount(1, $jobs);
        self::assertSame($member->id()->value(), $jobs[0]['recipient_id']);
        self::assertSame([], $this->jobs($second), 'A shared member does not route an event to their other group.');
        $outbox = static::getContainer()->get(WorkflowEventOutbox::class);
        $now = static::getContainer()->get(ClockInterface::class)->now();
        self::assertNotNull($outbox->claim($jobs[0]['id'], $now));
        self::assertNull($outbox->claim($jobs[0]['id'], $now), 'Two workers cannot claim a delivery twice.');
    }

    public function testPauseInvalidatesQueuedWorkAndDisconnectedEventCannotPublish(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Scoped event group']), 201)['id']);
        $draft = [
            'name' => 'Payout notification', 'trigger' => ['type' => 'event', 'event' => 'allowance.payout_offered'],
            'segment' => 'active_members', 'action' => ['channel' => 'push', 'message' => 'Confirm your payout.'],
        ];
        $path = $this->makeDraft($team, $draft);
        $published = $this->assertJsonResponse($this->postJson($path . '/publish', ['revision' => 1]));
        $this->record($team, $admin->id());
        self::assertCount(1, $this->jobs($team));
        $this->assertJsonResponse($this->postJson($path . '/pause', ['generation' => $published['generation']]));

        $outbox = static::getContainer()->get(WorkflowEventOutbox::class);
        self::assertNull($outbox->claim($this->jobs($team)[0]['id'], static::getContainer()->get(ClockInterface::class)->now()));
        $draft = ['name' => 'Disconnected', 'graph' => [
            'nodes' => [
                ['id' => 'event', 'kind' => 'event', 'value' => 'notification.policy_updated', 'position' => ['x' => 20, 'y' => 20]],
                ['id' => 'sms', 'kind' => 'sms', 'value' => 'Check the app.', 'position' => ['x' => 240, 'y' => 20]],
            ],
            'edges' => [],
        ]];
        $this->assertJsonResponse($this->putJson($path, ['revision' => 1, 'definition' => $draft]));
        self::assertSame(422, $this->postJson($path . '/publish', ['revision' => 2])->getStatusCode());
    }

    private function makeDraft(Uuid $team, array $definition): string
    {
        $path = '/api/teams/' . $team->value() . '/communication-workflows';
        $created = $this->assertJsonResponse($this->postJson($path, compact('definition')), 201);

        return $path . '/' . $created['id'];
    }

    private function record(Uuid $team, Uuid $recipient, bool $rollback = false): void
    {
        $container = static::getContainer();
        $connection = $container->get(Connection::class);
        $connection->beginTransaction();
        try {
            $container->get(WorkflowEventOutbox::class)->record('allowance.payout_offered', $team, $recipient);
            if ($rollback) {
                $connection->rollBack();
            } else {
                $connection->commit();
            }
        } catch (\Throwable $error) {
            $connection->rollBack();
            throw $error;
        }
    }

    private function jobs(Uuid $team): array
    {
        return static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT * FROM communication_workflow_event_jobs WHERE team_id=?',
            [$team->value()],
        );
    }
}
