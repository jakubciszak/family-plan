<?php

declare(strict_types=1);

namespace App\Presentation\Api;

use App\Notifications\Communication\Domain\ValueObject\SmsReminderEvent;
use App\Notifications\Communication\Infrastructure\Persistence\SmsReminderStore;
use App\Notifications\Communication\Application\Service\ScheduledSmsReminders;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Email;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/teams/{teamId}/sms-reminders', name: 'api_team_sms_reminders_')]
#[IsGranted('ROLE_ADMIN')]
final class SmsReminderApiController extends AbstractController
{
    public function __construct(
        private readonly SmsReminderStore $store,
        private readonly TeamMembershipRepositoryInterface $memberships,
        private readonly UserRepositoryInterface $users,
        private readonly ScheduledSmsReminders $reminders,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(string $teamId): JsonResponse
    {
        [$team] = $this->verifiedTeam($teamId);
        $stored = array_column($this->store->forTeam($team), null, 'event');

        return $this->json([
            'configured' => $this->reminders->isEnabled(),
            'timezone' => 'Europe/Warsaw',
            'rules' => array_map(static function (SmsReminderEvent $kind) use ($stored): array {
                $saved = $stored[$kind->value] ?? null;

                return [
                    'event' => $kind->value,
                    'time' => $saved['send_at'] ?? '17:00',
                    'enabled' => in_array($saved['enabled'] ?? false, [true, 1, '1', 't', 'true'], true),
                    'message' => $saved['message'] ?? $kind->defaultMessage(),
                ];
            }, SmsReminderEvent::cases()),
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/{event}', name: 'update', methods: ['PUT'])]
    public function update(string $teamId, string $event, Request $request): JsonResponse
    {
        [$team, $owner] = $this->verifiedTeam($teamId);
        if (SmsReminderEvent::tryFrom($event) === null) {
            throw $this->createNotFoundException('Unknown SMS reminder event');
        }

        if ($request->getContentTypeFormat() !== 'json') {
            return $this->json(['error' => 'A JSON request body is required.'], 415);
        }

        $raw = $request->getContent();
        $data = strlen($raw) <= 4096 ? json_decode($raw, true) : null;
        $time = $data['time'] ?? null;
        $enabled = $data['enabled'] ?? null;
        $message = is_string($data['message'] ?? null) ? trim($data['message']) : '';
        if (!is_string($time) || !preg_match('/^(?:0[89]|1[0-9]|20|21):[0-5][0-9]$/D', $time)
            || !is_bool($enabled) || $message === '' || $message === '0' || mb_strlen($message) > 160
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $message)) {
            return $this->json(['error' => 'Provide an enabled flag, a time from 08:00 to 21:59 and 1–160 characters of text.'], 400);
        }

        $this->store->save($team, $owner, $event, $time, $enabled, $message);

        return $this->json(['event' => $event, 'time' => $time, 'enabled' => $enabled, 'message' => $message]);
    }

    /** @return array{Uuid, Uuid} */
    private function verifiedTeam(string $teamId): array
    {
        try {
            $team = Uuid::fromString($teamId);
        } catch (\InvalidArgumentException) {
            throw $this->createNotFoundException('Team not found');
        }
        $account = $this->getUser();
        $user = $account === null ? null : $this->users->findByEmail(Email::fromString($account->getUserIdentifier()));
        if ($user === null || !$user->isActive() || !$user->isAdmin() || !$this->memberships->isAdmin($user->id(), $team)) {
            throw $this->createAccessDeniedException('Only the team admin can manage SMS reminders');
        }

        return [$team, $user->id()];
    }
}
