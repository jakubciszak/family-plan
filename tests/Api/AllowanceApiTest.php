<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Allowance\Domain\Entity\Payout;
use App\Allowance\Domain\Repository\PayoutRepositoryInterface;
use App\Allowance\Domain\ValueObject\Money;
use App\Shared\Domain\ValueObject\Uuid;
use App\Shared\Infrastructure\Clock\FixedClock;
use App\TaskManagement\Domain\Entity\TaskExecution;
use App\TaskManagement\Domain\Entity\TaskTemplate;
use App\TaskManagement\Domain\Repository\TaskExecutionRepositoryInterface;
use App\TaskManagement\Domain\Repository\TaskTemplateRepositoryInterface;
use App\TaskManagement\Domain\ValueObject\Frequency;
use App\TaskManagement\Domain\ValueObject\Points;
use App\TaskManagement\Domain\ValueObject\ScheduleConfig;
use App\TaskManagement\Domain\ValueObject\TaskName;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Email;
use App\UserManagement\Domain\ValueObject\Role;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Response;

class AllowanceApiTest extends ApiTestCase
{
    private string $teamId;

    private User $admin;

    private User $child;

    protected function setUp(): void
    {
        parent::setUp();

        $team = $this->createTeamAndAdmin();
        $this->teamId = $team['teamId'];
        $this->admin = $team['user'];
        $this->child = $this->memberOfTheTeam();
    }

    public function testAnAdminSetsWhatPointsAreWorthAndReadsItBack(): void
    {
        $this->assertSame(Response::HTTP_OK, $this->setRule('tasks', 50, 25, 1)->getStatusCode());

        $rules = $this->getJson('/api/allowance/rules?teamId=' . $this->teamId);

        $this->assertCount(1, $rules['rules']);
        $this->assertSame('tasks', $rules['rules'][0]['pointsAccount']);
        $this->assertSame(50, $rules['rules'][0]['minimumPoints']);
        $this->assertSame(25, $rules['rules'][0]['rateAmount']);
    }

    public function testSomeoneWhoDoesNotAdministerTheTeamCannotSetRules(): void
    {
        $this->loginAs($this->child);

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->setRule('tasks', 0, 25, 1)->getStatusCode());
    }

    public function testAWeekShowsWhatThePointsCollectedSoFarWouldPay(): void
    {
        $this->setRule('tasks', 50, 10, 1);
        $monday = $this->lastMonday();
        $this->earned($this->child, 60, $monday);

        $week = $this->week($monday);

        $this->assertSame(60, $week['points']);
        $this->assertSame(100, $week['expected']['total']);
        $this->assertNull($week['closure']);
    }

    public function testPointsUnderTheMinimumPayNothing(): void
    {
        $this->setRule('tasks', 50, 10, 1);
        $monday = $this->lastMonday();
        $this->earned($this->child, 40, $monday);

        $week = $this->week($monday);

        $this->assertSame(0, $week['expected']['total']);
        $this->assertFalse($week['expected']['lines'][0]['reachedMinimum']);
    }

    public function testAWeekUnderTheMinimumSaysHowManyPointsAreMissing(): void
    {
        $this->setRule('tasks', 50, 10, 1);
        $monday = $this->lastMonday();
        $this->earned($this->child, 40, $monday);

        $line = $this->week($monday)['expected']['lines'][0];

        $this->assertSame(10, $line['missingPoints']);
        $this->assertSame(0, $line['amount']);
    }

    public function testClosingAWeekPutsTheMoneyOnTheWaitingAccount(): void
    {
        $this->setRule('tasks', 0, 10, 1);
        $monday = $this->lastMonday();
        $this->earned($this->child, 60, $monday);

        $closed = $this->assertJsonResponse($this->closeWeek($monday));

        $this->assertNotNull($closed['closure']);
        $this->assertSame(600, $closed['closure']['total']);

        $wallet = $this->getJson('/api/allowance/wallet?userId=' . $this->child->id()->value());

        $this->assertSame(600, $wallet['pending']);
        $this->assertArrayNotHasKey('available', $wallet);
    }

    public function testAWeekStillRunningCannotBeClosed(): void
    {
        $this->setRule('tasks', 0, 10, 1);
        $thisMonday = (new DateTimeImmutable())->modify('monday this week')->setTime(0, 0);

        $response = $this->closeWeek($thisMonday);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testAWeekIsOnlyClosedOnce(): void
    {
        $this->setRule('tasks', 0, 10, 1);
        $monday = $this->lastMonday();
        $this->earned($this->child, 60, $monday);

        $this->closeWeek($monday);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->closeWeek($monday)->getStatusCode());
    }

    public function testOpeningAWeekAgainTakesTheMoneyBackOff(): void
    {
        $this->setRule('tasks', 0, 10, 1);
        $monday = $this->lastMonday();
        $this->earned($this->child, 60, $monday);
        $this->closeWeek($monday);

        $reopened = $this->assertJsonResponse($this->postJson('/api/allowance/weeks/reopen', [
            'userId' => $this->child->id()->value(),
            'weekStart' => $monday->format('Y-m-d'),
        ]));

        $this->assertNull($reopened['closure']);
        $this->assertSame(0, $this->getJson('/api/allowance/wallet?userId=' . $this->child->id()->value())['pending']);
    }

    public function testMoreCannotBePaidOutThanIsWaiting(): void
    {
        $this->earnAndClose(600);

        $response = $this->postJson('/api/allowance/payouts', [
            'userId' => $this->child->id()->value(),
            'amount' => 601,
        ]);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testPartOfWhatIsWaitingCanBeHandedOverAndTheOwnerConfirmsIt(): void
    {
        $this->earnAndClose(600);

        $offered = $this->assertJsonResponse($this->postJson('/api/allowance/payouts', [
            'userId' => $this->child->id()->value(),
            'amount' => 400,
            'note' => 'Reszta w piatek',
        ]), Response::HTTP_CREATED);

        $this->assertCount(1, $offered['awaitingConfirmation']);
        $this->assertSame(600, $offered['pending']);

        $this->loginAs($this->child);
        $wallet = $this->assertJsonResponse(
            $this->postJson('/api/allowance/payouts/' . $offered['awaitingConfirmation'][0]['id'] . '/confirm', [])
        );

        $this->assertSame(200, $wallet['pending']);
        $this->assertSame(400, $wallet['available']);
        $this->assertSame([], $wallet['awaitingConfirmation']);
    }

    public function testPayoutWorkflowOnlyEnqueuesForTheIssuingGroupAndActualRecipient(): void
    {
        $this->earnAndClose(600);
        $offerDraft = $this->publishWorkflow($this->teamId, 'allowance.payout_offered');
        $confirmDraft = $this->publishWorkflow($this->teamId, 'allowance.payout_confirmed');

        $other = $this->createTeamAndAdmin();
        $otherTeam = Uuid::fromString($other['teamId']);
        static::getContainer()->get(TeamMembershipRepositoryInterface::class)
            ->join($otherTeam, $this->child->id(), TeamRole::member());
        $otherOfferDraft = $this->publishWorkflow($other['teamId'], 'allowance.payout_offered');
        $otherConfirmDraft = $this->publishWorkflow($other['teamId'], 'allowance.payout_confirmed');

        $this->loginAs($this->admin);
        $response = $this->postJson('/api/allowance/payouts', [
            'userId' => $this->child->id()->value(),
            'amount' => 601,
        ]);
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame([], $this->workflowJobs($offerDraft));

        $offered = $this->assertJsonResponse($this->postJson('/api/allowance/payouts', [
            'userId' => $this->child->id()->value(),
            'amount' => 400,
            'note' => 'No payout data belongs in the workflow payload',
        ]), Response::HTTP_CREATED);
        $payoutId = $offered['awaitingConfirmation'][0]['id'];
        $expected = [['team_id' => $this->teamId, 'recipient_id' => $this->child->id()->value()]];

        self::assertSame($expected, $this->workflowJobs($offerDraft));
        self::assertSame([], $this->workflowJobs($otherOfferDraft));

        $this->loginAs($other['user']);
        self::assertSame(Response::HTTP_FORBIDDEN, $this->postJson('/api/allowance/payouts/' . $payoutId . '/cancel', [])->getStatusCode());

        $this->loginAs($this->child);
        $this->assertJsonResponse($this->postJson('/api/allowance/payouts/' . $payoutId . '/confirm', []));
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->postJson('/api/allowance/payouts/' . $payoutId . '/confirm', [])->getStatusCode());

        self::assertSame($expected, $this->workflowJobs($confirmDraft));
        self::assertSame([], $this->workflowJobs($otherConfirmDraft));
        self::assertSame(400, $this->getJson('/api/allowance/wallet')['available']);
    }

    public function testAnAmbiguousLegacyPayoutDoesNotGuessAWorkflowGroup(): void
    {
        $this->earnAndClose(600);
        $firstDraft = $this->publishWorkflow($this->teamId, 'allowance.payout_offered');
        $other = $this->createTeamAndAdmin();
        $secondTeam = Uuid::fromString($other['teamId']);
        $memberships = static::getContainer()->get(TeamMembershipRepositoryInterface::class);
        $memberships->join($secondTeam, $this->child->id(), TeamRole::member());
        $memberships->join($secondTeam, $this->admin->id(), TeamRole::admin());
        $secondDraft = $this->publishWorkflow($other['teamId'], 'allowance.payout_offered');

        $this->loginAs($this->admin);
        $data = ['userId' => $this->child->id()->value(), 'amount' => 100];
        self::assertSame(Response::HTTP_FORBIDDEN, $this->postJson('/api/allowance/payouts', $data + ['teamId' => Uuid::generate()->value()])->getStatusCode());
        $this->assertJsonResponse($this->postJson('/api/allowance/payouts', $data), Response::HTTP_CREATED);
        self::assertSame([], $this->workflowJobs($firstDraft));
        self::assertSame([], $this->workflowJobs($secondDraft));

        $this->assertJsonResponse($this->postJson('/api/allowance/payouts', $data + ['teamId' => $secondTeam->value()]), Response::HTTP_CREATED);
        self::assertSame([], $this->workflowJobs($firstDraft));
        self::assertSame([['team_id' => $secondTeam->value(), 'recipient_id' => $this->child->id()->value()]], $this->workflowJobs($secondDraft));
    }

    public function testPrivateWalletWorkflowOnlyMatchesItsPublicationOwnerOnce(): void
    {
        $firstDraft = $this->publishWorkflow($this->teamId, 'allowance.income_recorded');
        $secondTeam = $this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Second team of the same administrator']), 201)['id'];
        $secondDraft = $this->publishWorkflow($secondTeam, 'allowance.income_recorded');

        $this->loginAs($this->child);
        $income = ['amount' => 100, 'description' => 'Private booking'];
        $this->assertJsonResponse($this->postJson('/api/allowance/income', $income), Response::HTTP_CREATED);
        self::assertSame([], $this->workflowJobs($firstDraft));
        self::assertSame([], $this->workflowJobs($secondDraft));

        $this->loginAs($this->admin);
        $this->assertJsonResponse($this->postJson('/api/allowance/income', $income), Response::HTTP_CREATED);
        self::assertSame([['team_id' => $this->teamId, 'recipient_id' => $this->admin->id()->value()]], $this->workflowJobs($firstDraft));
        self::assertSame([], $this->workflowJobs($secondDraft));
    }

    private function publishWorkflow(string $team, string $event): string
    {
        $path = '/api/teams/' . $team . '/communication-workflows';
        $node = static fn (string $id, string $kind, string $value): array => compact('id', 'kind', 'value') + ['position' => ['x' => 30, 'y' => 30]];
        $definition = ['name' => 'Payout workflow', 'graph' => [
            'nodes' => [$node('start', 'event', $event), $node('action', 'sms', 'Check the app.'), $node('end', 'end', '')],
            'edges' => [
                ['from' => 'start', 'port' => 'next', 'to' => 'action'],
                ['from' => 'action', 'port' => 'next', 'to' => 'end'],
            ],
        ]];
        $draft = $this->assertJsonResponse($this->postJson($path, compact('definition')), 201);
        $published = $this->assertJsonResponse($this->postJson($path . '/' . $draft['id'] . '/publish', ['revision' => 1]));
        self::assertTrue($published['active']);

        return $draft['id'];
    }

    private function workflowJobs(string $draftId): array
    {
        return static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT team_id, recipient_id FROM communication_workflow_event_jobs WHERE draft_id=?',
            [$draftId],
        );
    }

    public function testTheSameMoneyCannotBeOfferedTwiceBeforeItIsConfirmed(): void
    {
        $this->earnAndClose(600);

        $this->postJson('/api/allowance/payouts', ['userId' => $this->child->id()->value(), 'amount' => 400]);

        $response = $this->postJson('/api/allowance/payouts', [
            'userId' => $this->child->id()->value(),
            'amount' => 400,
        ]);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testNobodyCanSpendMoreThanTheyHaveInHand(): void
    {
        $this->loginAs($this->child);

        $response = $this->postJson('/api/allowance/expenses', ['amount' => 100, 'description' => 'Lody']);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testMoneyFromSomewhereElseCanBeBookedAndSpent(): void
    {
        $this->loginAs($this->child);

        $wallet = $this->assertJsonResponse(
            $this->postJson('/api/allowance/income', ['amount' => 5000, 'description' => 'Babcia']),
            Response::HTTP_CREATED
        );
        $this->assertSame(5000, $wallet['available']);

        $wallet = $this->assertJsonResponse(
            $this->postJson('/api/allowance/expenses', ['amount' => 1500, 'description' => 'Lody']),
            Response::HTTP_CREATED
        );

        $this->assertSame(3500, $wallet['available']);
        $this->assertSame(1500, $wallet['spent']);

        $ledger = $this->getJson('/api/allowance/ledger');

        $this->assertCount(2, $ledger['bookings']);
        $this->assertSame('expense', $ledger['bookings'][0]['type']);
    }

    public function testMoneyPutAsideForAGoalLeavesTheSpendableWallet(): void
    {
        $this->loginAs($this->child);
        $this->postJson('/api/allowance/income', ['amount' => 5000, 'description' => 'Babcia']);

        $goals = $this->assertJsonResponse(
            $this->postJson('/api/allowance/goals', ['name' => 'Hulajnoga', 'target' => 4000]),
            Response::HTTP_CREATED
        );
        $goalId = $goals['goals'][0]['id'];

        $goals = $this->assertJsonResponse($this->postJson('/api/allowance/goals/' . $goalId . '/put-aside', [
            'amount' => 4000,
        ]));

        $this->assertSame(4000, $goals['goals'][0]['saved']);
        $this->assertTrue($goals['goals'][0]['reached']);
        $this->assertSame(100, $goals['goals'][0]['percent']);

        $wallet = $this->getJson('/api/allowance/wallet');

        $this->assertSame(1000, $wallet['available']);
        $this->assertSame(4000, $wallet['putAside']);
    }

    public function testMoneyPutAsideCanBeTakenBack(): void
    {
        $this->loginAs($this->child);
        $this->postJson('/api/allowance/income', ['amount' => 5000, 'description' => 'Babcia']);
        $goalId = $this->assertJsonResponse(
            $this->postJson('/api/allowance/goals', ['name' => 'Hulajnoga', 'target' => 4000]),
            Response::HTTP_CREATED
        )['goals'][0]['id'];
        $this->postJson('/api/allowance/goals/' . $goalId . '/put-aside', ['amount' => 4000]);

        $goals = $this->assertJsonResponse($this->postJson('/api/allowance/goals/' . $goalId . '/take-back', [
            'amount' => 1000,
        ]));

        $this->assertSame(3000, $goals['goals'][0]['saved']);
        $this->assertFalse($goals['goals'][0]['reached']);
        $this->assertSame(2000, $this->getJson('/api/allowance/wallet')['available']);
    }

    public function testNobodyPutsAsideMoreThanTheyHave(): void
    {
        $this->loginAs($this->child);
        $goalId = $this->assertJsonResponse(
            $this->postJson('/api/allowance/goals', ['name' => 'Hulajnoga', 'target' => 4000]),
            Response::HTTP_CREATED
        )['goals'][0]['id'];

        $response = $this->postJson('/api/allowance/goals/' . $goalId . '/put-aside', ['amount' => 100]);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testGivingUpOnAGoalReturnsWhatWasPutAside(): void
    {
        $this->loginAs($this->child);
        $this->postJson('/api/allowance/income', ['amount' => 5000, 'description' => 'Babcia']);
        $goalId = $this->assertJsonResponse(
            $this->postJson('/api/allowance/goals', ['name' => 'Hulajnoga', 'target' => 4000]),
            Response::HTTP_CREATED
        )['goals'][0]['id'];
        $this->postJson('/api/allowance/goals/' . $goalId . '/put-aside', ['amount' => 4000]);

        $goals = $this->assertJsonResponse($this->deleteJson('/api/allowance/goals/' . $goalId));

        $this->assertSame([], $goals['goals']);
        $this->assertSame(5000, $this->getJson('/api/allowance/wallet')['available']);
    }

    public function testNobodyTouchesSomeoneElsesGoals(): void
    {
        $this->loginAs($this->child);
        $goalId = $this->assertJsonResponse(
            $this->postJson('/api/allowance/goals', ['name' => 'Hulajnoga', 'target' => 4000]),
            Response::HTTP_CREATED
        )['goals'][0]['id'];

        $this->loginAs($this->admin);

        $this->assertSame(
            Response::HTTP_FORBIDDEN,
            $this->postJson('/api/allowance/goals/' . $goalId . '/put-aside', ['amount' => 100])->getStatusCode()
        );
    }

    public function testAnAdminSeesOnlyPayoutBalancesButAStrangerDoesNot(): void
    {
        $this->earnAndClose(600);

        $this->assertSame(600, $this->getJson('/api/allowance/wallet?userId=' . $this->child->id()->value())['pending']);

        $this->loginAs($this->authenticate());
        $this->client->request('GET', '/api/allowance/wallet?userId=' . $this->child->id()->value());

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
    }

    public function testPayoutSummaryIncludesMoreThanTheHistoryPage(): void
    {
        $repository = static::getContainer()->get(PayoutRepositoryInterface::class);
        $clock = new FixedClock(new DateTimeImmutable('2026-01-01'));
        $awaiting = Payout::offer(Uuid::generate(), $this->child->id(), Money::fromMinorUnits(100), $this->admin->id(), null, $clock);
        $repository->save($awaiting);

        for ($i = 0; $i < 51; ++$i) {
            $clock = new FixedClock(new DateTimeImmutable('2026-02-01'));
            $payout = Payout::offer(Uuid::generate(), $this->child->id(), Money::fromMinorUnits(100), $this->admin->id(), null, $clock);
            $payout->confirm(Uuid::generate(), $clock);
            $repository->save($payout);
        }

        $summary = $this->getJson('/api/allowance/wallet?userId=' . $this->child->id()->value());
        $this->assertSame(5100, $summary['paid']);
        $this->assertSame($awaiting->id()->value(), $summary['awaitingConfirmation'][0]['id']);
    }

    public function testPrivateMoneyIsHiddenFromTheAdminThroughoutAPayout(): void
    {
        $this->earnAndClose(600);
        $this->loginAs($this->child);
        $this->postJson('/api/allowance/income', ['amount' => 5000, 'description' => 'Private income']);
        $this->postJson('/api/allowance/expenses', ['amount' => 700, 'description' => 'Private expense']);
        $goal = $this->assertJsonResponse(
            $this->postJson('/api/allowance/goals', ['name' => 'Private goal', 'target' => 1000]),
            Response::HTTP_CREATED
        )['goals'][0]['id'];
        $this->postJson('/api/allowance/goals/' . $goal . '/put-aside', ['amount' => 1000]);
        $this->loginAs($this->admin);

        $summary = $this->getJson('/api/allowance/wallet?userId=' . $this->child->id()->value());
        $this->assertSame(['currency', 'pending', 'paid', 'awaitingConfirmation'], array_keys($summary));
        $this->assertSame(600, $summary['pending']);
        $this->assertSame(0, $summary['paid']);

        $offered = $this->assertJsonResponse($this->postJson('/api/allowance/payouts', [
            'userId' => $this->child->id()->value(),
            'amount' => 400,
        ]), Response::HTTP_CREATED);
        $this->assertSame(array_keys($summary), array_keys($offered));
        $this->assertSame(0, $offered['paid']);
        $payoutId = $offered['awaitingConfirmation'][0]['id'];

        $this->loginAs($this->child);
        $this->postJson('/api/allowance/payouts/' . $payoutId . '/confirm', []);
        $this->postJson('/api/allowance/expenses', ['amount' => 100, 'description' => 'Another expense']);
        $own = $this->getJson('/api/allowance/wallet?userId=' . $this->child->id()->value());
        $this->assertSame(3600, $own['available']);
        $this->assertSame(1000, $own['putAside']);
        $this->assertSame(5000, $own['otherIncome']);
        $this->assertSame(800, $own['spent']);
        $this->getJson('/api/allowance/ledger?userId=' . $this->child->id()->value());
        $this->getJson('/api/allowance/goals?userId=' . $this->child->id()->value());

        $this->loginAs($this->admin);
        $paid = $this->getJson('/api/allowance/wallet?userId=' . $this->child->id()->value());
        $this->assertSame(array_keys($summary), array_keys($paid));
        $this->assertSame(200, $paid['pending']);
        $this->assertSame(400, $paid['paid']);
        $history = $this->getJson('/api/allowance/payouts?userId=' . $this->child->id()->value());
        $this->assertSame('confirmed', $history['payouts'][0]['status']);

        $offered = $this->assertJsonResponse($this->postJson('/api/allowance/payouts', [
            'userId' => $this->child->id()->value(),
            'amount' => 200,
        ]), Response::HTTP_CREATED);
        $cancelled = $this->assertJsonResponse($this->postJson(
            '/api/allowance/payouts/' . $offered['awaitingConfirmation'][0]['id'] . '/cancel',
            []
        ));
        $this->assertSame($paid, $cancelled);

        foreach (['ledger', 'goals', 'goals?all=1'] as $endpoint) {
            $separator = str_contains($endpoint, '?') ? '&' : '?';
            $this->client->request('GET', '/api/allowance/' . $endpoint . $separator . 'userId=' . $this->child->id()->value());
            $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }

        $this->assertArrayHasKey('available', $this->getJson('/api/allowance/wallet'));
    }

    public function testAWeekCannotBeOpenedAgainOnceTheMoneyIsInTheirHands(): void
    {
        $this->earnAndClose(600);
        $offered = $this->assertJsonResponse(
            $this->postJson('/api/allowance/payouts', [
                'userId' => $this->child->id()->value(),
                'amount' => 600,
            ]),
            Response::HTTP_CREATED
        );

        $this->loginAs($this->child);
        $this->postJson('/api/allowance/payouts/' . $offered['awaitingConfirmation'][0]['id'] . '/confirm', []);
        $this->loginAs($this->admin);

        $response = $this->postJson('/api/allowance/weeks/reopen', [
            'userId' => $this->child->id()->value(),
            'weekStart' => $this->lastMonday()->format('Y-m-d'),
        ]);

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testABookingTheSystemMadeCarriesWhatItWasAboutInsteadOfASentence(): void
    {
        $this->earnAndClose(600);
        $this->loginAs($this->child);

        $ledger = $this->getJson('/api/allowance/ledger');
        $booking = $ledger['bookings'][0];

        $this->assertSame('week_closed', $booking['type']);
        $this->assertSame('', $booking['description']);
        $this->assertSame($this->lastMonday()->format('Y-m-d'), $booking['context']['week']);
    }

    public function testAGoalBookingNamesTheGoalItWasFor(): void
    {
        $this->loginAs($this->child);
        $this->postJson('/api/allowance/income', ['amount' => 5000, 'description' => 'Babcia']);
        $goalId = $this->assertJsonResponse(
            $this->postJson('/api/allowance/goals', ['name' => 'Hulajnoga', 'target' => 4000]),
            Response::HTTP_CREATED
        )['goals'][0]['id'];
        $this->postJson('/api/allowance/goals/' . $goalId . '/put-aside', ['amount' => 4000]);

        $booking = $this->getJson('/api/allowance/ledger')['bookings'][0];

        $this->assertSame('goal_allocation', $booking['type']);
        $this->assertSame('', $booking['description']);
        $this->assertSame('Hulajnoga', $booking['context']['goal']);
    }

    private function earnAndClose(int $expected): void
    {
        $this->setRule('tasks', 0, 10, 1);
        $monday = $this->lastMonday();
        $this->earned($this->child, intdiv($expected, 10), $monday);
        $this->closeWeek($monday);
    }

    private function setRule(string $account, int $minimumPoints, int $rateAmount, int $ratePerPoints): Response
    {
        return $this->putJson('/api/allowance/rules', [
            'teamId' => $this->teamId,
            'pointsAccount' => $account,
            'minimumPoints' => $minimumPoints,
            'rateAmount' => $rateAmount,
            'ratePerPoints' => $ratePerPoints,
        ]);
    }

    private function closeWeek(DateTimeImmutable $monday): Response
    {
        return $this->postJson('/api/allowance/weeks/close', [
            'userId' => $this->child->id()->value(),
            'weekStart' => $monday->format('Y-m-d'),
        ]);
    }

    private function week(DateTimeImmutable $monday): array
    {
        return $this->getJson(sprintf(
            '/api/allowance/weeks?userId=%s&weekStart=%s',
            $this->child->id()->value(),
            $monday->format('Y-m-d')
        ));
    }

    private function lastMonday(): DateTimeImmutable
    {
        return (new DateTimeImmutable())->modify('monday this week')->modify('-7 days')->setTime(0, 0);
    }

    private function memberOfTheTeam(): User
    {
        $child = User::create(
            Uuid::generate(),
            'Dziecko',
            Email::fromString(sprintf('child-%s@example.com', uniqid())),
            password_hash('password123', PASSWORD_BCRYPT),
            Role::USER
        );

        static::getContainer()->get(UserRepositoryInterface::class)->save($child);
        static::getContainer()->get(TeamMembershipRepositoryInterface::class)->join(
            Uuid::fromString($this->teamId),
            $child->id(),
            TeamRole::member()
        );

        return $child;
    }

    private function earned(User $user, int $points, DateTimeImmutable $on): void
    {
        $template = TaskTemplate::create(
            Uuid::generate(),
            TaskName::fromString('Zmywanie'),
            'opis',
            Points::fromInt($points),
            Frequency::fromString('daily'),
            ScheduleConfig::daily()
        );
        static::getContainer()->get(TaskTemplateRepositoryInterface::class)->save($template);

        $clock = new FixedClock($on);
        $execution = TaskExecution::takeFromTemplate(
            Uuid::generate(),
            $template->id(),
            $template->name(),
            $template->description(),
            $template->points(),
            $user->id(),
            $on
        );
        $execution->complete($user->id(), $clock);
        $execution->approve($user->id(), $clock);

        static::getContainer()->get(TaskExecutionRepositoryInterface::class)->save($execution);
    }
}
