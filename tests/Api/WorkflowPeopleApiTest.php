<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowDraftStore;
use App\Notifications\Domain\Repository\InAppNotificationRepositoryInterface;
use App\Notifications\Domain\Entity\InAppNotification;
use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Domain\Entity\TaskTemplate;
use App\TaskManagement\Domain\Repository\TaskTemplateRepositoryInterface;
use App\TaskManagement\Domain\ValueObject\Frequency;
use App\TaskManagement\Domain\ValueObject\Points;
use App\TaskManagement\Domain\ValueObject\ScheduleConfig;
use App\TaskManagement\Domain\ValueObject\TaskName;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\ValueObject\Role;
use Doctrine\DBAL\Connection;

final class WorkflowPeopleApiTest extends ApiTestCase
{
    public function testInvitationAndDepartureChooseOnlyAnActiveGroupMember(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->team('The only inviting team');
        $other = $this->team('No invitations here');
        $invite = $this->publication($team, $admin, 'team.member_invited');
        $outside = $this->publication($other, $admin, 'team.member_invited');
        $accept = $this->publication($team, $admin, 'team.invitation_accepted');
        $remove = $this->publication($team, $admin, 'team.member_removed');

        $member = $this->authenticate(Role::USER);
        $this->loginAs($admin);
        $token = $this->assertJsonResponse($this->postJson('/api/teams/' . $team . '/invite', [
            'email' => $member->email()->value(), 'role' => 'member',
        ]), 201)['invitation']['token'];
        self::assertSame([$admin->id()->value()], $this->queued($invite));
        self::assertSame([], $this->queued($outside));

        self::assertSame(403, $this->postJson('/api/teams/invitations/' . $token . '/accept', [])->getStatusCode());
        self::assertSame([], $this->queued($accept));

        $this->loginAs($member);
        $this->assertJsonResponse($this->postJson('/api/teams/invitations/' . $token . '/accept', []));
        self::assertSame([$member->id()->value()], $this->queued($accept));

        $this->loginAs($admin);
        $path = '/api/teams/' . $team . '/members/' . $member->id()->value();
        $this->assertJsonResponse($this->deleteJson($path));
        $this->assertJsonResponse($this->deleteJson($path));
        self::assertSame([$admin->id()->value()], $this->queued($remove));
    }

    public function testRegistrationUsesOnlyTheVerifiedInvitationAndNotifiesItsInviter(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->team('Inviting group');
        $other = $this->team('Other group');
        $inside = $this->publication($team, $admin, 'user.registered');
        $outside = $this->publication($other, $admin, 'user.registered');
        $email = sprintf('workflow-register-%s@example.com', uniqid());
        $token = $this->assertJsonResponse($this->postJson('/api/teams/' . $team . '/invite', [
            'email' => $email, 'role' => 'member',
        ]), 201)['invitation']['token'];
        $this->assertJsonResponse($this->postJson('/api/auth/register', [
            'name' => 'Not the invitee', 'email' => 'other-' . $email, 'password' => 'password123', 'inviteToken' => $token,
        ]), 201);
        self::assertSame([], $this->queued($inside));
        $this->assertJsonResponse($this->postJson('/api/auth/register', [
            'name' => 'Invited member', 'email' => $email, 'password' => 'password123', 'inviteToken' => $token,
        ]), 201);
        self::assertSame([$admin->id()->value()], $this->queued($inside));
        self::assertSame([], $this->queued($outside));
    }

    public function testOnlyCredentialLoginAndActualLogoutYieldPersonalEvents(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->team('Known group');
        $other = $this->team('Unrelated group');
        $login = $this->publication($team, $admin, 'user.logged_in');
        $logout = $this->publication($team, $admin, 'user.logged_out');
        $outside = $this->publication($other, $admin, 'user.logged_in');
        $member = $this->authenticate(Role::USER);
        $this->memberships()->join(Uuid::fromString($team), $member->id(), TeamRole::member());

        $credentials = ['email' => $member->email()->value(), 'password' => 'password123'];
        self::assertSame(401, $this->postJson('/api/auth/token', ['password' => 'bad-password'] + $credentials)->getStatusCode());
        self::assertSame([], $this->queued($login));

        $token = $this->assertJsonResponse($this->postJson('/api/auth/token', $credentials))['token'];
        $this->client->request('GET', '/api/auth/me', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([$member->id()->value()], $this->queued($login), 'Bearer use is not a new sign-in');
        self::assertSame([], $this->queued($outside));
        $this->client->request('POST', '/api/auth/logout', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([$member->id()->value()], $this->queued($logout));

        $this->memberships()->join(Uuid::fromString($other), $member->id(), TeamRole::member());
        $this->assertJsonResponse($this->postJson('/api/auth/token', $credentials));
        self::assertSame([$member->id()->value()], $this->queued($login), 'No guessing between two groups');
        self::assertSame([], $this->queued($outside));
    }

    public function testBulkReadQueuesOnceAndCannotSignalAcrossGroups(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->team('Notifications here');
        $other = $this->team('No notifications here');
        $draft = $this->publication($team, $admin, 'notification.read');
        $outside = $this->publication($other, $admin, 'notification.read');
        $member = $this->authenticate(Role::USER);
        $this->memberships()->join(Uuid::fromString($team), $member->id(), TeamRole::member());

        $notifications = self::getContainer()->get(InAppNotificationRepositoryInterface::class);
        $ids = [Uuid::generate(), Uuid::generate()];
        foreach ($ids as $id) {
            $notifications->save(InAppNotification::raise($id, $member->id(), 'Test', null, [], new \DateTimeImmutable()));
        }
        $this->assertJsonResponse($this->postJson('/api/notifications/read-all', ['ids' => array_map(fn (Uuid $id) => $id->value(), $ids)]));
        $this->assertJsonResponse($this->postJson('/api/notifications/' . $ids[0]->value() . '/read', []));
        self::assertSame([$member->id()->value()], $this->queued($draft));
        self::assertSame([], $this->queued($outside));
    }

    public function testPublishAndPauseAreRealTransitionsNotReplays(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->team('Publication events');
        $publish = $this->publication($team, $admin, 'workflow.published');
        $pause = $this->publication($team, $admin, 'workflow.paused');
        $path = '/api/teams/' . $team . '/communication-workflows';
        $id = $this->assertJsonResponse($this->postJson($path, ['definition' => $this->scheduleDraft()]), 201)['id'];
        $path .= '/' . $id;
        $first = $this->assertJsonResponse($this->postJson($path . '/publish', ['revision' => 1]));
        self::assertSame($first, $this->assertJsonResponse($this->postJson($path . '/publish', ['revision' => 1])));
        self::assertSame([$admin->id()->value()], $this->queued($publish));
        $this->assertJsonResponse($this->postJson($path . '/pause', ['generation' => $first['generation']]));
        $this->assertJsonResponse($this->postJson($path . '/pause', ['generation' => $first['generation']]));
        self::assertSame([$admin->id()->value()], $this->queued($pause));
    }

    public function testGuardianAndReminderChangesDoNotQueueOnAnIdenticalRetry(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->team('Scoped SMS settings');
        $reminder = $this->publication($team, $admin, 'sms.reminder_changed');
        $guardian = $this->publication($team, $admin, 'sms.guardian_requirement_changed');
        $member = $this->authenticate(Role::USER);
        $groupId = Uuid::fromString($team);
        $this->memberships()->join($groupId, $member->id(), TeamRole::member());
        $this->assertJsonResponse($this->putJson('/api/auth/phone-number', ['phoneNumber' => '+48500000001']));
        $this->loginAs($admin);
        self::getContainer()->get(GuardianSmsPolicy::class)->grant(
            $groupId, $admin->id(), $member->id(), new \DateTimeImmutable('+1 day'),
        );
        $rule = ['enabled' => true, 'time' => '17:00', 'message' => 'Review tasks'];
        for ($i = 0; $i < 2; ++$i) {
            $this->assertJsonResponse($this->putJson('/api/teams/' . $team . '/sms-reminders/streak_at_risk', $rule));
            $this->assertJsonResponse($this->putJson('/api/teams/' . $team . '/members/' . $member->id()->value() . '/guardian-sms', ['required' => true]));
        }
        self::assertSame([$admin->id()->value()], $this->queued($reminder));
        self::assertSame([$member->id()->value()], $this->queued($guardian));
    }

    public function testStatusRuleUsesItsOwnTeamNotActorsOtherTeams(): void
    {
        $admin = $this->authenticate(Role::ADMIN);
        $team = $this->team('Rule group');
        $other = $this->team('Other rule group');
        $create = $this->publication($team, $admin, 'status_rule.created');
        $outside = $this->publication($other, $admin, 'status_rule.created');
        $update = $this->publication($team, $admin, 'status_rule.updated');
        $activate = $this->publication($team, $admin, 'status_rule.activated');
        $deactivate = $this->publication($team, $admin, 'status_rule.deactivated');

        $template = TaskTemplate::create(Uuid::generate(), TaskName::fromString('Fixture chore'), '', Points::fromInt(1),
            Frequency::DAILY, ScheduleConfig::daily(), null, null, Uuid::fromString($team));
        self::getContainer()->get(TaskTemplateRepositoryInterface::class)->save($template);
        $data = ['name' => 'Test rule', 'description' => 'A rule to exercise workflows',
            'conditionType' => 'last_execution_cooldown', 'conditionConfig' => ['cooldownDays' => 3]];
        $path = '/api/status-change-rules';
        $this->assertJsonResponse($this->postJson($path, ['taskTemplateId' => $template->id()->value()] + $data), 201);
        $rule = $this->db()->fetchOne('SELECT id FROM status_change_rules WHERE task_template_id=?', [$template->id()->value()]);
        self::assertIsString($rule);
        $path .= '/' . $rule;
        $changed = ['name' => 'Changed rule'] + $data;
        for ($i = 0; $i < 2; ++$i) {
            $this->assertJsonResponse($this->putJson($path, $changed));
            $this->assertJsonResponse($this->postJson($path . '/deactivate', []));
        }
        for ($i = 0; $i < 2; ++$i) {
            $this->assertJsonResponse($this->postJson($path . '/activate', []));
        }
        foreach ([$create, $update, $activate, $deactivate] as $trigger) {
            self::assertSame([$admin->id()->value()], $this->queued($trigger));
        }
        self::assertSame([], $this->queued($outside));
    }

    public function testChangingDeliveryPreferencesDoesNotSendOnAReorderedReplay(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->team('Member preferences');
        $draft = $this->publication($team, $admin, 'notification.preferences_changed');
        $member = $this->authenticate(Role::USER);
        $this->memberships()->join(Uuid::fromString($team), $member->id(), TeamRole::member());
        $options = [['name' => 'sms', 'enabled' => true], ['name' => 'push', 'enabled' => false]];
        $path = '/api/user-settings/' . $member->id()->value();
        $this->assertJsonResponse($this->putJson($path, ['preference_type' => 'notifications', 'options' => $options]));
        $this->assertJsonResponse($this->putJson($path, ['preference_type' => 'notifications', 'options' => array_reverse($options)]));
        self::assertSame([$member->id()->value()], $this->queued($draft));
    }

    /** Seed only the publication; the tests exercise real mutations and the actual transactional outbox. */
    private function publication(string $team, User $owner, string $code): string
    {
        $id = self::getContainer()->get(WorkflowDraftStore::class)->create(Uuid::fromString($team), $this->scheduleDraft())['id'];
        $this->db()->insert('communication_workflow_event_publications', [
            'draft_id' => $id, 'team_id' => $team, 'owner_id' => $owner->id()->value(),
            'generation' => Uuid::generate()->value(), 'revision' => 1, 'event_code' => $code, 'definition' => '{}',
            'published_at' => '2000-01-01 00:00:00+00',
        ]);
        return $id;
    }

    private function scheduleDraft(): array
    {
        return [
            'name' => 'Fixture', 'trigger' => ['type' => 'schedule', 'at' => '17:00'],
            'segment' => 'open_chores', 'action' => ['channel' => 'sms', 'message' => 'Check recent activity.'],
        ];
    }

    private function team(string $name): string
    {
        return $this->assertJsonResponse($this->postJson('/api/teams', ['name' => $name]), 201)['id'];
    }

    private function queued(string $draft): array
    {
        return $this->db()->fetchFirstColumn(
            'SELECT recipient_id FROM communication_workflow_event_jobs WHERE draft_id=? ORDER BY recorded_at',
            [$draft],
        );
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function memberships(): TeamMembershipRepositoryInterface
    {
        return self::getContainer()->get(TeamMembershipRepositoryInterface::class);
    }
}
