<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Notifications\Communication\Application\Service\ScheduledSmsReminders;
use App\Notifications\Communication\Application\Service\SmsReminderCandidates;
use App\Notifications\Communication\Domain\ValueObject\SmsReminderEvent;
use App\Notifications\Communication\Infrastructure\Persistence\SmsReminderStore;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowDraftStore;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowPublicationStore;
use App\Notifications\Communication\Service\NotificationOrchestrator;
use App\Notifications\Infrastructure\Adapter\SmsApiAdapter;
use App\Party\Application\Service\PartyResponsibilities;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Application\Service\TaskTypePool;
use App\TaskManagement\Domain\Entity\BonusPointsRule;
use App\TaskManagement\Domain\Entity\TaskExecution;
use App\TaskManagement\Domain\Entity\TaskTemplate;
use App\TaskManagement\Domain\Repository\BonusPointsRuleRepositoryInterface;
use App\TaskManagement\Domain\Repository\TaskExecutionRepositoryInterface;
use App\TaskManagement\Domain\Repository\TaskTemplateRepositoryInterface;
use App\TaskManagement\Domain\Service\StreakDailyPoints;
use App\TaskManagement\Domain\ValueObject\Frequency;
use App\TaskManagement\Domain\ValueObject\Points;
use App\TaskManagement\Domain\ValueObject\RuleConfig;
use App\TaskManagement\Domain\ValueObject\ScheduleConfig;
use App\TaskManagement\Domain\ValueObject\TaskName;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Role;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SmsReminderApiTest extends ApiTestCase
{
    public function testTeamAdminCanSaveRulesButCannotManageAnotherTeam(): void
    {
        $team = $this->createTeamAndAdmin();
        $path = '/api/teams/' . $team['teamId'] . '/sms-reminders';
        $list = $this->getJson($path);
        self::assertFalse($list['configured']);
        self::assertCount(3, $list['rules']);
        self::assertSame([false, false, false], array_column($list['rules'], 'enabled'));

        $rule = ['enabled' => true, 'time' => '17:00', 'message' => 'Masz jeszcze szansę uratować serię.'];
        self::assertSame(200, $this->putJson($path . '/streak_at_risk', $rule)->getStatusCode());
        $updated = array_column($this->getJson($path)['rules'], null, 'event')['streak_at_risk'];
        self::assertSame($rule, ['enabled' => $updated['enabled'], 'time' => $updated['time'], 'message' => $updated['message']]);
        self::assertSame(400, $this->putJson($path . '/streak_at_risk', ['time' => '03:00'] + $rule)->getStatusCode());
        self::assertSame(404, $this->putJson($path . '/invented', $rule)->getStatusCode());
        $this->authenticate(Role::ADMIN);
        self::assertSame(403, $this->putJson($path . '/streak_at_risk', $rule)->getStatusCode());
        $member = $this->authenticate(Role::USER);
        self::assertSame(403, $this->putJson($path . '/streak_at_risk', $rule)->getStatusCode());
        self::getContainer()->get(TeamMembershipRepositoryInterface::class)->join(Uuid::fromString($team['teamId']), $member->id(), TeamRole::admin());
        self::assertCount(3, $this->getJson($path)['rules']);
        self::assertSame(200, $this->putJson($path . '/streak_at_risk', $rule)->getStatusCode());
    }

    public function testSchedulerChecksTheStreakAtLocalTimeAndDoesNotRetryAnUncertainSend(): void
    {
        $team = $this->createTeamAndAdmin();
        $teamId = Uuid::fromString($team['teamId']);
        $ruleOwner = $this->authenticate(Role::USER);
        self::getContainer()->get(TeamMembershipRepositoryInterface::class)->join($teamId, $ruleOwner->id(), TeamRole::admin());
        $path = '/api/teams/' . $team['teamId'] . '/sms-reminders/streak_at_risk';
        self::assertSame(200, $this->putJson($path, ['enabled' => true, 'time' => '17:00', 'message' => 'Zajrzyj do Family Plan.'])->getStatusCode());
        $member = $this->authenticate(Role::USER);
        $container = self::getContainer();
        $members = $container->get(TeamMembershipRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $members->join($teamId, $member->id(), TeamRole::member());
        $member->updatePhoneNumber('+48500000001');
        $users->save($member);

        $clock = new class implements ClockInterface {
            public DateTimeImmutable $current;
            public function now(): DateTimeImmutable { return $this->current; }
        };
        $clock->current = new DateTimeImmutable('2026-12-15 15:59:00Z');
        $template = TaskTemplate::create(Uuid::generate(), TaskName::fromString('Fixture chore'), '', Points::fromInt(1),
            Frequency::DAILY, ScheduleConfig::daily(), null, null, $teamId);
        $templates = $container->get(TaskTemplateRepositoryInterface::class);
        $templates->save($template);
        $executionRepo = $container->get(TaskExecutionRepositoryInterface::class);
        $yesterday = new DateTimeImmutable('2026-12-14 16:00:00Z');
        $execution = TaskExecution::takeFromTemplate(Uuid::generate(), $template->id(), $template->name(), '',
            Points::fromInt(1), $member->id(), $yesterday);
        $execution->complete($member->id(), $clock, $yesterday);
        $execution->approve(Uuid::fromString($team['adminId']), $clock);
        $executionRepo->save($execution);
        $bonusRules = $container->get(BonusPointsRuleRepositoryInterface::class);
        $bonusRules->save(BonusPointsRule::create(Uuid::generate(), $teamId, 'Test series', '', Points::fromInt(2),
            RuleConfig::consecutiveDays(3, 1, $template->id())));

        $http = new MockHttpClient(static fn () => new MockResponse('{"error":8}'));
        $gateway = new SmsApiAdapter($http, 'https://api.smsapi.pl', 'test-only', 'FamilyPlan', true);
        $store = new SmsReminderStore($container->get(Connection::class));
        $candidates = new SmsReminderCandidates($executionRepo, $templates, new TaskTypePool($executionRepo, $clock),
            $bonusRules, new StreakDailyPoints($executionRepo), $container->get(PartyResponsibilities::class));
        $runner = new ScheduledSmsReminders($gateway, $store, $candidates, $members, $users, $container->get(GuardianSmsPolicy::class),
            $container->get(NotificationOrchestrator::class), $clock, new NullLogger(), true, $container->get(WorkflowPublicationStore::class));

        self::assertTrue($candidates->matches(SmsReminderEvent::AvailableTask, $teamId, Uuid::fromString($team['adminId']), $clock->current));
        self::assertFalse($candidates->matches(SmsReminderEvent::AvailableTask, Uuid::generate(), $member->id(), $clock->current));

        self::assertSame(0, $runner->run(false)['eligible']); // 16:59 Warsaw.
        $clock->current = new DateTimeImmutable('2026-12-15 16:00:00Z');
        self::assertSame(0, $runner->run(false)['eligible']); // No recipient opt-in.
        $policy = $container->get(GuardianSmsPolicy::class);
        $policy->grant($teamId, $ruleOwner->id(), $member->id(), $container->get(ClockInterface::class)->now()->modify('+1 day'));
        self::assertTrue($policy->setRequired($teamId, $ruleOwner->id(), $member->id(), true));

        self::assertSame(['eligible' => 1, 'accepted' => 0, 'failed' => 0], $runner->run(true));
        self::assertSame(0, $http->getRequestsCount());
        self::assertSame(['eligible' => 1, 'accepted' => 0, 'failed' => 1], $runner->run(false));
        self::assertSame(0, $runner->run(false)['failed']);
        self::assertSame(1, $http->getRequestsCount());

        $today = new DateTimeImmutable('2026-12-15 16:00:00Z');
        $open = TaskExecution::takeFromTemplate(Uuid::generate(), $template->id(), $template->name(), '',
            Points::fromInt(1), $member->id(), $today);
        $executionRepo->save($open);
        self::assertTrue($candidates->matches(SmsReminderEvent::OpenChores, $teamId, $member->id(), $today));
        self::assertFalse($candidates->matches(SmsReminderEvent::OpenChores, Uuid::generate(), $member->id(), $today));
        $publications = $container->get(WorkflowPublicationStore::class);
        $drafts = $container->get(WorkflowDraftStore::class);
        $definition = [
            'name' => 'Live chores', 'trigger' => ['type' => 'schedule', 'at' => '17:00'],
            'segment' => 'open_chores', 'action' => ['channel' => 'sms', 'message' => 'Open task reminder'],
        ];
        $draft = $drafts->create($teamId, $definition);
        $id = Uuid::fromString($draft['id']);
        $published = $publications->publish($teamId, $id, $ruleOwner->id(), 1, $clock->current->modify('+1 minute'));
        self::assertTrue($published['active']);
        self::assertSame(0, $runner->run(false)['failed'], 'A workflow published after the slot does not replay it.');
        self::assertSame(1, $http->getRequestsCount());

        $publications->pause($teamId, $id, Uuid::fromString($published['generation']), $clock->current);
        self::assertNotContains($id->value(), array_column($publications->enabled(), 'draft_id'));
        $published = $publications->publish($teamId, $id, $ruleOwner->id(), 1, $clock->current->modify('-1 minute'));
        $drafts->update($teamId, $id, 1, array_replace($definition, ['action' => ['channel' => 'sms', 'message' => 'Unpublished message']]));
        $store->save($teamId, $ruleOwner->id(), 'open_chores', '17:00', true, 'Legacy message');
        $requests = [];
        $successHttp = new MockHttpClient(static function ($method, $url, $options) use (&$requests) {
            $requests[] = $options['body'];
            return new MockResponse('{"count":1,"list":[{"id":"test-id","status":"QUEUE"}]}');
        });
        $successGateway = new SmsApiAdapter($successHttp, 'https://api.smsapi.pl', 'test-only', 'FamilyPlan', true);
        $liveRunner = new ScheduledSmsReminders($successGateway, $store, $candidates, $members, $users, $policy,
            $container->get(NotificationOrchestrator::class), $clock, new NullLogger(), true, $publications);
        self::assertSame(0, $liveRunner->run(true)['accepted']);
        self::assertSame([], $requests);
        self::assertSame(1, $liveRunner->run(false)['accepted']);
        self::assertSame(0, $liveRunner->run(false)['accepted']);
        self::assertCount(1, $requests);
        self::assertStringContainsString('Open task reminder', urldecode($requests[0]));
        self::assertStringNotContainsString('Unpublished message', urldecode($requests[0]));
        $loadedRun = array_column($publications->enabled(), null, 'draft_id')[$id->value()];
        $publications->pause($teamId, $id, Uuid::fromString($published['generation']), $clock->current);
        self::assertFalse($publications->claimIfCurrent($loadedRun, $member->id(), '2026-12-16', $store), 'A paused run cannot claim a new recipient.');

        $open->complete($member->id(), $clock);
        $executionRepo->save($open);
        self::assertFalse($candidates->matches(SmsReminderEvent::OpenChores, $teamId, $member->id(), $today));
        self::assertFalse($candidates->matches(SmsReminderEvent::StreakAtRisk, $teamId, $member->id(), $today)); // Awaiting approval.
    }
}
