<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Notifications\Communication\Infrastructure\Persistence\ManualSmsCooldownStore;
use App\Notifications\Domain\ValueObject\NotificationChannel;
use App\Notifications\Domain\ValueObject\NotificationMessage;
use App\Notifications\Domain\ValueObject\Recipient;
use App\Notifications\Infrastructure\Adapter\SmsApiAdapter;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Entity\User;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserSettings\Domain\Repository\UserSettingsRepositoryInterface;
use App\UserSettings\Domain\ValueObject\PreferenceType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class SmsMessageApiController extends AbstractController
{
    public function __construct(
        private readonly TeamMembershipRepositoryInterface $memberships,
        private readonly UserRepositoryInterface $users,
        private readonly SmsApiAdapter $sms,
        private readonly UserSettingsRepositoryInterface $settings,
        private readonly ManualSmsCooldownStore $cooldowns,
    ) {
    }

    #[Route('/api/teams/{teamId}/members/{userId}/sms', name: 'api_team_member_sms_send', methods: ['POST'])]
    public function send(string $teamId, string $userId, Request $request): JsonResponse
    {
        $authenticated = $this->getUser();
        $actor = $authenticated instanceof User ? $this->users->findById($authenticated->id()) : null;
        if ($actor === null || !$actor->isActive() || !$actor->isAdmin()) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        try {
            $team = Uuid::fromString(strtolower($teamId));
            $recipient = Uuid::fromString(strtolower($userId));
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        if (!$this->memberships->isAdmin($actor->id(), $team)) {
            return new JsonResponse(['error' => 'forbidden'], 403);
        }

        if (!$this->memberships->isMember($recipient, $team)) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        if ($request->getContentTypeFormat() !== 'json') {
            return new JsonResponse(['error' => 'invalid_message'], 415);
        }

        $raw = $request->getContent();
        $payload = strlen($raw) <= 4096 ? json_decode($raw, true) : null;
        $message = is_string($payload['message'] ?? null) ? trim($payload['message']) : '';
        if ($message === '' || $message === '0' || mb_strlen($message) > 160 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $message)) {
            return new JsonResponse(['error' => 'invalid_message'], 422);
        }

        $target = $this->users->findById($recipient);
        $phone = $target?->phoneNumber();
        if (!$target?->isActive() || $phone === null || trim($phone) === '') {
            return new JsonResponse(['error' => 'missing_phone'], 422);
        }

        $channels = $this->settings->findByUserId($recipient)?->getPreferenceByType(PreferenceType::notifications());
        if (!$channels?->isOptionEnabled('sms')) {
            return new JsonResponse(['error' => 'sms_recipient_opted_out'], 422);
        }

        if (!$this->sms->isConfigured()) {
            return new JsonResponse(['error' => 'sms_disabled'], 503);
        }

        if (!$this->cooldowns->reserve($actor->id())) {
            return new JsonResponse(['error' => 'sms_rate_limited'], 429, ['Retry-After' => (string) ManualSmsCooldownStore::SECONDS]);
        }

        try {
            $this->sms->send(Recipient::phoneNumber($phone), NotificationMessage::create($message), NotificationChannel::sms());
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => 'invalid_phone'], 422);
        } catch (\RuntimeException) {
            // A transport failure can be ambiguous. Do not retry automatically.
            return new JsonResponse(['error' => 'sms_unconfirmed'], 502);
        }

        return new JsonResponse(['status' => 'accepted'], 202);
    }
}
