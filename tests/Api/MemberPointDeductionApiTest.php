<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Allowance\Application\Service\WeeklyPoints;
use App\Allowance\Domain\ValueObject\WeekStart;
use App\PointsManagement\Domain\Repository\UserWalletRepositoryInterface;
use App\PointsManagement\Domain\Service\PointsLedger;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\ValueObject\Role;

final class MemberPointDeductionApiTest extends ApiTestCase
{
    public function testOnlyIssuingGroupAdminCanBookAndReasonStaysScoped(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = $this->newTeam('Issuing group');
        $otherAdmin = $this->authenticate(Role::USER);
        $otherTeam = $this->newTeam('Other group');
        $member = $this->authenticate(Role::USER);
        $userId = $member->id()->value();
        $outsider = $this->authenticate(Role::USER);
        $memberships = static::getContainer()->get(TeamMembershipRepositoryInterface::class);
        $memberships->join(Uuid::fromString($team), $member->id(), TeamRole::member());
        $memberships->join(Uuid::fromString($otherTeam), $member->id(), TeamRole::member());
        $memberships->join(Uuid::fromString($team), $outsider->id(), TeamRole::member());

        $path = "/api/teams/$team/members/$userId/point-deductions";
        $options = "/api/points/members/$userId/deduction-options";
        $payload = ['points' => -5, 'reason' => '  Spóźnienie  ', 'requestId' => Uuid::generate()->value()];

        self::assertSame(403, $this->postJson($path, $payload)->getStatusCode());
        $this->authenticate(Role::ADMIN);
        self::assertSame(403, $this->postJson($path, $payload)->getStatusCode());
        $this->loginAs($otherAdmin);
        self::assertSame(403, $this->postJson($path, $payload)->getStatusCode());

        $this->loginAs($admin);
        self::assertSame([['id' => $team, 'name' => 'Issuing group']], $this->getJson($options)['teams']);
        self::assertSame(404, $this->postJson("/api/teams/$team/members/" . $otherAdmin->id()->value() . '/point-deductions', $payload)->getStatusCode());
        foreach ([['points' => 5], ['points' => '-5'], ['points' => 0], ['points' => -10001], ['reason' => '  '], ['reason' => str_repeat('a', 256)]] as $invalid) {
            self::assertSame(422, $this->postJson($path, $invalid + $payload)->getStatusCode());
        }
        $entry = $this->assertJsonResponse($this->postJson($path, $payload), 201);
        self::assertSame($entry, $this->assertJsonResponse($this->postJson($path, $payload), 201));
        self::assertSame(409, $this->postJson($path, ['reason' => 'Different'] + $payload)->getStatusCode());
        self::assertSame(-5, static::getContainer()->get(PointsLedger::class)->balances($member->id())['tasks']);

        self::assertSame(-5, static::getContainer()->get(UserWalletRepositoryInterface::class)->findByUserId($member->id())->balance()->value());

        $date = $entry['date'];
        $weekly = static::getContainer()->get(WeeklyPoints::class);
        $weekStart = WeekStart::fromString($date);
        self::assertSame(-5, $weekly->of($member->id(), $weekStart, Uuid::fromString($team))['tasks']);
        self::assertSame(0, $weekly->of($member->id(), $weekStart, Uuid::fromString($otherTeam))['tasks']);
        $day = "/api/points/day?date=$date";
        $this->loginAs($otherAdmin);
        self::assertSame([], $this->getJson("$day&userId=$userId")['tasks']);
        self::assertSame(0, $this->getJson("/api/points/leaderboard?teamId=$otherTeam&weekStart=$date")['standings'][0]['total']);

        $this->loginAs($member);
        self::assertSame([], $this->getJson($options)['teams']);
        $details = $this->getJson($day);
        self::assertSame(-5, $details['total']);
        self::assertCount(1, $details['tasks']);
        self::assertSame($entry['id'], $details['tasks'][0]['id']);
        self::assertSame('point_deduction', $details['tasks'][0]['kind']);
        self::assertSame('Spóźnienie', $details['tasks'][0]['name']);
        self::assertSame(-5, $details['tasks'][0]['points']);
        self::assertSame(-5, $this->getJson("/api/points/week?weekStart=$date")['total']);
        $dayRow = array_values(array_filter($this->getJson("/api/points/week?weekStart=$date")['days'],
            static fn (array $row) => $row['date'] === $date))[0];
        self::assertFalse($dayRow['inStreak']);
        self::assertFalse($dayRow['reachedThreshold']);

        $this->loginAs($admin);
        self::assertSame(-5, $this->getJson("$day&userId=$userId")['total']);
    }

    private function newTeam(string $name): string
    {
        return $this->assertJsonResponse($this->postJson('/api/teams', ['name' => $name]), 201)['id'];
    }
}
