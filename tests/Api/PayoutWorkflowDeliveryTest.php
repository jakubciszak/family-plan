<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Allowance\Domain\Service\MoneyLedger;
use App\Allowance\Domain\ValueObject\AccountRef;
use App\Allowance\Domain\ValueObject\Money;
use App\Allowance\Domain\ValueObject\TransactionType;
use App\Notifications\Application\Service\NotificationFacade;
use App\Notifications\Communication\Application\Service\EventWorkflowRunner;
use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Notifications\Communication\Application\Service\SmsReminderCandidates;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowEventOutbox;
use App\Notifications\Infrastructure\Adapter\SmsApiAdapter;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Role;
use App\UserSettings\Domain\Repository\UserSettingsRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class PayoutWorkflowDeliveryTest extends ApiTestCase
{
    public function testRealPayoutApiRunsThePublishedSmsExactlyOnceInTheChosenGroup(): void
    {
        // This worker test drains the queue. Do not consume jobs left by other API fixtures.
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE communication_workflow_event_jobs SET claimed_at=CURRENT_TIMESTAMP WHERE claimed_at IS NULL');
        $admin = $this->authenticate(Role::USER);
        $teamA = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Event household A']), 201)['id']);
        $teamB = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Event household B']), 201)['id']);
        $child = $this->authenticate(Role::USER);
        $child->updatePhoneNumber('+48500000001');
        $container = static::getContainer();
        $container->get(UserRepositoryInterface::class)->save($child);
        $members = $container->get(TeamMembershipRepositoryInterface::class);
        $members->join($teamA, $child->id(), TeamRole::member());
        $members->join($teamB, $child->id(), TeamRole::member());
        $policy = $container->get(GuardianSmsPolicy::class);
        $policy->grant($teamA, $admin->id(), $child->id(), $container->get(ClockInterface::class)->now()->modify('+1 day'));
        self::assertTrue($policy->setRequired($teamA, $admin->id(), $child->id(), true));
        $this->loginAs($admin);
        foreach ([$teamA, $teamB] as $idx => $team) {
            $path = '/api/teams/' . $team->value() . '/communication-workflows';
            $created = $this->assertJsonResponse($this->postJson($path, ['definition' => [
                'name' => 'Payout SMS', 'trigger' => ['type' => 'event', 'event' => 'allowance.payout_offered'],
                'segment' => 'active_members', 'action' => ['channel' => 'sms', 'message' => 'Check payout ' . $idx . '.'],
            ]]), 201);
            $this->assertJsonResponse($this->postJson($path . '/' . $created['id'] . '/publish', ['revision' => 1]));
        }

        $ledger = static::getContainer()->get(MoneyLedger::class);
        $ledger->transfer($child->id(), AccountRef::earnings(), AccountRef::pending(), Money::fromMinorUnits(100), TransactionType::WEEK_CLOSED, "Test settlement");
        $this->assertJsonResponse($this->postJson('/api/allowance/payouts', [
            'userId' => $child->id()->value(), 'teamId' => $teamA->value(), 'amount' => 100,
        ]), 201);
        $http = new MockHttpClient(static fn () => new MockResponse('{"count":1,"list":[{"id":"test-only","status":"QUEUE"}]}'));
        $container = static::getContainer();
        $runner = new EventWorkflowRunner(
            $container->get(WorkflowEventOutbox::class), $container->get(ClockInterface::class),
            $container->get(TeamMembershipRepositoryInterface::class), $container->get(UserRepositoryInterface::class),
            $container->get(UserSettingsRepositoryInterface::class), $container->get(SmsReminderCandidates::class),
            $container->get(GuardianSmsPolicy::class), new SmsApiAdapter($http, 'https://api.smsapi.pl', 'test-only', 'FamilyPlan', true),
            $container->get(NotificationFacade::class), $container->get(EntityManagerInterface::class), new NullLogger(), true,
        );
        self::assertSame(1, $runner->run()['dispatched']);
        self::assertSame(0, $runner->run()['dispatched']);
        self::assertSame(1, $http->getRequestsCount());
    }
}
