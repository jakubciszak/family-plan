<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Role;
use Doctrine\DBAL\Connection;

final class GuardianSmsApiTest extends ApiTestCase
{
    public function testVerifiedGuardianControlsOnlyLinkedChildInOwnTeam(): void
    {
        $otherAdmin = $this->authenticate(Role::USER);
        $team = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Household']), 201)['id']);
        $elsewhere = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Other team']), 201)['id']);
        $guardian = $this->authenticate(Role::USER);
        $child = $this->authenticate(Role::USER);
        $adult = $this->authenticate(Role::USER);

        $members = static::getContainer()->get(TeamMembershipRepositoryInterface::class);
        $members->join($team, $guardian->id(), TeamRole::admin());
        $members->join($team, $child->id(), TeamRole::member());
        $members->join($team, $adult->id(), TeamRole::member());
        $members->join($elsewhere, $child->id(), TeamRole::member());
        $child->updatePhoneNumber('+48500000001');
        static::getContainer()->get(UserRepositoryInterface::class)->save($child);

        $policy = static::getContainer()->get(GuardianSmsPolicy::class);
        $expiry = static::getContainer()->get(ClockInterface::class)->now()->modify('+1 day');
        $policy->grant($team, $guardian->id(), $child->id(), $expiry);
        $base = '/api/teams/' . $team->value() . '/members';
        $setting = $base . '/' . $child->id()->value() . '/guardian-sms';
        $manual = $base . '/' . $child->id()->value() . '/sms';
        $otherManual = '/api/teams/' . $elsewhere->value() . '/members/' . $child->id()->value() . '/sms';
        $this->loginAs($child);
        self::assertFalse($this->getJson('/api/auth/phone-number')['guardianSmsRequired']);
        self::assertSame(403, $this->putJson($setting, ['required' => true])->getStatusCode());

        $this->loginAs($otherAdmin);
        self::assertSame(403, $this->putJson($setting, ['required' => true])->getStatusCode());
        $othersRoster = array_column($this->getJson($base)['members'], null, 'userId');
        self::assertArrayNotHasKey('guardianSmsRequired', $othersRoster[$child->id()->value()]);

        $this->loginAs($guardian);
        $roster = array_column($this->getJson($base)['members'], null, 'userId');
        self::assertFalse($roster[$child->id()->value()]['guardianSmsRequired']);
        self::assertArrayNotHasKey('guardianSmsRequired', $roster[$adult->id()->value()]);
        self::assertSame(403, $this->putJson($base . '/' . $adult->id()->value() . '/guardian-sms', ['required' => true])->getStatusCode());
        self::assertSame('sms_recipient_opted_out', $this->assertJsonResponse($this->postJson($manual, ['message' => 'Fixture']), 422)['error']);
        self::assertSame(422, $this->putJson($setting, ['required' => 'true'])->getStatusCode());
        self::assertTrue($this->assertJsonResponse($this->putJson($setting, ['required' => true]))['required']);
        self::assertSame('sms_disabled', $this->assertJsonResponse($this->postJson($manual, ['message' => 'Fixture']), 503)['error']);

        $this->loginAs($otherAdmin);
        self::assertSame('sms_recipient_opted_out', $this->assertJsonResponse($this->postJson($manual, ['message' => 'Fixture']), 422)['error']);
        self::assertSame('sms_recipient_opted_out', $this->assertJsonResponse($this->postJson($otherManual, ['message' => 'Fixture']), 422)['error']);
        $this->loginAs($child);
        self::assertTrue($this->getJson('/api/auth/phone-number')['guardianSmsRequired']);
        self::assertFalse(static::getContainer()->get(GuardianSmsPolicy::class)->optedIn($child->id()));
        self::assertFalse($this->assertJsonResponse($this->putJson('/api/auth/phone-number', ['phoneNumber' => '+48500000002']))['guardianSmsRequired']);

        $this->loginAs($guardian);
        self::assertSame('sms_recipient_opted_out', $this->assertJsonResponse($this->postJson($manual, ['message' => 'Fixture']), 422)['error']);
        self::assertFalse($this->assertJsonResponse($this->putJson($setting, ['required' => false]))['required']);
        self::assertTrue($this->assertJsonResponse($this->putJson($setting, ['required' => true]))['required']);
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE guardian_sms_grants SET expires_at=? WHERE child_id=?',
            ['2000-01-01 00:00:00', $child->id()->value()]);
        self::assertSame(403, $this->putJson($setting, ['required' => true])->getStatusCode());
        self::assertFalse(static::getContainer()->get(GuardianSmsPolicy::class)->requires($child->id(), $team));

        $policy = static::getContainer()->get(GuardianSmsPolicy::class);
        $policy->grant($team, $guardian->id(), $child->id(), $expiry);
        self::assertTrue($this->assertJsonResponse($this->putJson($setting, ['required' => true]))['required']);
        $members = static::getContainer()->get(TeamMembershipRepositoryInterface::class);
        $members->leave($team, $child->id());
        $members->join($team, $child->id(), TeamRole::member());
        self::assertFalse(static::getContainer()->get(GuardianSmsPolicy::class)->requires($child->id(), $team));
        self::assertSame(403, $this->putJson($setting, ['required' => true])->getStatusCode());
    }
}
