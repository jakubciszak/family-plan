<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Notifications\Infrastructure\Adapter\SmsApiAdapter;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use App\Shared\Domain\ValueObject\Uuid;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Email;
use App\UserManagement\Domain\ValueObject\Role;
use App\UserSettings\Domain\Entity\UserSettings;
use App\UserSettings\Domain\Repository\UserSettingsRepositoryInterface;
use App\UserSettings\Domain\ValueObject\PreferenceOption;
use App\UserSettings\Domain\ValueObject\PreferenceType;
use App\UserSettings\Domain\ValueObject\UserPreference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ManualSmsApiTest extends ApiTestCase
{
    public function testOwnPhoneCanBeNormalizedEditedAndCleared(): void
    {
        $url = '/api/auth/phone-number';
        self::assertNull($this->getJson($url)['phoneNumber']);
        self::assertSame('+48123456789', $this->assertJsonResponse($this->putJson($url, ['phoneNumber' => '123 456 789']))['phoneNumber']);
        self::assertSame('+48123456789', $this->getJson($url)['phoneNumber']);
        $this->assertJsonResponse($this->putJson($url, ['phoneNumber' => '123']), 422);
        self::assertSame('+48123456789', $this->getJson($url)['phoneNumber']);
        self::assertNull($this->assertJsonResponse($this->putJson($url, ['phoneNumber' => null]))['phoneNumber']);
    }

    public function testManualSmsIsLimitedToAdminOfTheRecipientsTeamAndOptedInRecipient(): void
    {
        $team = $this->newTeam();
        $target = $this->anotherAccount();
        $stranger = Uuid::generate();
        $this->assertJsonResponse($this->postJson($this->smsUrl($team, $stranger), ['message' => 'Hello']), 404);
        $url = $this->smsUrl($team, $target->id());
        $this->join($team, $target);
        self::assertSame('invalid_message', $this->assertJsonResponse($this->postJson($url, ['message' => str_repeat('x', 161)]), 422)['error']);
        self::assertSame('sms_recipient_opted_out', $this->assertJsonResponse($this->postJson($url, ['message' => 'Hello']), 422)['error']);
        $this->optIn($target);
        self::assertSame('sms_disabled', $this->assertJsonResponse($this->postJson($url, ['message' => 'Hello']), 503)['error']);
        $this->loginAs($target);
        $this->assertJsonResponse($this->postJson($url, ['message' => 'Hello']), 403);
        $otherAdmin = $this->authenticate(Role::ADMIN);
        $this->join($team, $otherAdmin);
        $this->assertJsonResponse($this->postJson($url, ['message' => 'Hello']), 403);
        $regularTeamAdmin = $this->authenticate(Role::USER);
        static::getContainer()->get(TeamMembershipRepositoryInterface::class)->join(Uuid::fromString($team), $regularTeamAdmin->id(), TeamRole::admin());
        self::assertSame('sms_disabled', $this->assertJsonResponse($this->postJson($url, ['message' => 'Hello']), 503)['error']);
    }

    public function testProviderAcceptanceAndRateLimitThroughHttpEndpoint(): void
    {
        $team = $this->newTeam();
        $target = $this->anotherAccount();
        $this->join($team, $target);
        $this->optIn($target);
        $teamAdmin = $this->authenticate(Role::USER);
        static::getContainer()->get(TeamMembershipRepositoryInterface::class)->join(Uuid::fromString($team), $teamAdmin->id(), TeamRole::admin());
        $transport = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://api.smsapi.pl/sms.do', $url);
            parse_str($options['body'], $body);
            self::assertSame('48123456789', (string) $body['to']);
            self::assertSame('Hello', $body['message']);

            return new MockResponse('{"list":[{"id":"test-only"}]}');
        });
        $this->client->disableReboot();
        static::getContainer()->set(SmsApiAdapter::class, new SmsApiAdapter(
            $transport, 'https://api.smsapi.pl', 'test-token', 'Test', true,
        ));
        $url = $this->smsUrl($team, $target->id());
        self::assertSame('accepted', $this->assertJsonResponse($this->postJson($url, [
            'message' => 'Hello',
            'phoneNumber' => '+48111111111',
        ]), 202)['status']);
        $this->assertJsonResponse($this->postJson($url, ['message' => 'Hello again']), 429);
        self::assertSame(1, $transport->getRequestsCount());
    }

    private function newTeam(): string
    {
        return $this->assertJsonResponse($this->postJson('/api/teams', [
            'name' => 'SMS test team',
        ]), 201)['id'];
    }

    private function anotherAccount(): User
    {
        $user = User::create(Uuid::generate(), 'SMS test member', Email::fromString(uniqid('sms-test-') . '@example.com'), 'test-hash', Role::USER);
        $user->updatePhoneNumber('+48123456789');
        static::getContainer()->get(UserRepositoryInterface::class)->save($user);

        return $user;
    }

    private function join(string $team, User $user): void
    {
        static::getContainer()->get(TeamMembershipRepositoryInterface::class)->join(Uuid::fromString($team), $user->id(), TeamRole::member());
    }

    private function optIn(User $user): void
    {
        $settings = UserSettings::create($user->id());
        $settings->updatePreference(UserPreference::create(PreferenceType::notifications(), [PreferenceOption::create('sms', true)]));
        static::getContainer()->get(UserSettingsRepositoryInterface::class)->save($settings);
    }

    private function smsUrl(string $team, Uuid $user): string
    {
        return '/api/teams/' . $team . '/members/' . $user->value() . '/sms';
    }
}
