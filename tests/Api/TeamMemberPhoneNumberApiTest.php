<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Notifications\Communication\Application\Service\GuardianSmsPolicy;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\UserManagement\Domain\ValueObject\Role;

final class TeamMemberPhoneNumberApiTest extends ApiTestCase
{
    public function testGroupAdminCanFillMissingNumberButCannotSeeOrReplaceIt(): void
    {
        $admin = $this->authenticate(Role::USER);
        $team = Uuid::fromString($this->assertJsonResponse($this->postJson('/api/teams', ['name' => 'Household']), 201)['id']);
        $member = $this->authenticate(Role::USER);
        $other = $this->authenticate(Role::USER);
        $super = $this->authenticate(Role::ADMIN);
        $membership = static::getContainer()->get(TeamMembershipRepositoryInterface::class);
        $membership->join($team, $member->id(), TeamRole::member());

        $base = '/api/teams/' . $team->value() . '/members';
        $id = $member->id()->value();
        $path = $base . '/' . $id . '/phone-number';
        $phone = ['phoneNumber' => '500 000 123'];

        self::assertSame(403, $this->putJson($path, $phone)->getStatusCode(), 'Global admin outside group');
        $this->loginAs($member);
        self::assertSame(403, $this->putJson($path, $phone)->getStatusCode(), 'Ordinary member');
        $roster = array_column($this->getJson($base)['members'], null, 'userId');
        self::assertArrayNotHasKey('canAddPhoneNumber', $roster[$id]);
        self::assertNull($this->getJson('/api/auth/phone-number')['phoneNumber']);

        $this->loginAs($admin);
        $roster = array_column($this->getJson($base)['members'], null, 'userId');
        self::assertTrue($roster[$id]['canAddPhoneNumber']);
        self::assertArrayNotHasKey('phoneNumber', $roster[$id]);
        self::assertSame(404, $this->putJson($base . '/' . $other->id()->value() . '/phone-number', $phone)->getStatusCode(), 'Outside group');
        foreach (['bad', null, ''] as $invalid) {
            self::assertSame('invalid_phone', $this->assertJsonResponse($this->putJson($path, ['phoneNumber' => $invalid]), 422)['error']);
        }

        self::assertSame(['canAddPhoneNumber' => false], $this->assertJsonResponse($this->putJson($path, $phone)));
        self::assertSame('phone_already_set', $this->assertJsonResponse($this->putJson($path, ['phoneNumber' => '500 000 456']), 409)['error']);
        $roster = array_column($this->getJson($base)['members'], null, 'userId');
        self::assertArrayNotHasKey('canAddPhoneNumber', $roster[$id]);
        self::assertArrayNotHasKey('phoneNumber', $roster[$id]);

        $this->loginAs($member);
        $account = $this->getJson('/api/auth/phone-number');
        self::assertSame('+48500000123', $account['phoneNumber']);
        self::assertFalse($account['guardianSmsRequired']);
        self::assertFalse(static::getContainer()->get(GuardianSmsPolicy::class)->optedIn($member->id()));
        self::assertSame('+48500000456', $this->assertJsonResponse($this->putJson('/api/auth/phone-number', ['phoneNumber' => '500 000 456']))['phoneNumber']);
    }
}
