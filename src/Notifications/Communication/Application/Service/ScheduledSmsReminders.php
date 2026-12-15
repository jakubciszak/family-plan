<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Application\Service;

use App\Notifications\Communication\Domain\ValueObject\NotificationEvent;
use App\Notifications\Communication\Domain\ValueObject\SmsReminderEvent;
use App\Notifications\Communication\Infrastructure\Persistence\SmsReminderStore;
use App\Notifications\Communication\Service\NotificationOrchestrator;
use App\Notifications\Domain\ValueObject\NotificationChannel;
use App\Notifications\Domain\ValueObject\NotificationMessage;
use App\Notifications\Domain\ValueObject\Recipient;
use App\Notifications\Infrastructure\Adapter\SmsApiAdapter;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserSettings\Domain\Repository\UserSettingsRepositoryInterface;
use App\UserSettings\Domain\ValueObject\PreferenceType;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ScheduledSmsReminders
{
    public function __construct(
        private SmsApiAdapter $gateway,
        private SmsReminderStore $store,
        private SmsReminderCandidates $candidates,
        private TeamMembershipRepositoryInterface $memberships,
        private UserRepositoryInterface $users,
        private UserSettingsRepositoryInterface $settings,
        private NotificationOrchestrator $notifications,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire('%env(bool:SMS_REMINDERS_ENABLED)%')] private bool $enabled,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled && $this->gateway->isConfigured();
    }

    /** @return array{eligible: int, accepted: int, failed: int} */
    public function run(bool $dryRun): array
    {
        $result = ['eligible' => 0, 'accepted' => 0, 'failed' => 0];
        if (!$dryRun && !$this->isEnabled()) {
            return $result;
        }

        $now = $this->clock->now()->setTimezone(new DateTimeZone('Europe/Warsaw'));
        $today = $now->setTime(0, 0);
        $day = $today->format('Y-m-d');
        if (!$dryRun && $now->format('H:i') === '12:00') {
            $this->store->purgeBefore($today->modify('-30 days')->format('Y-m-d'));
        }

        foreach ($this->store->enabled() as $rule) {
            $kind = SmsReminderEvent::tryFrom($rule['event']);
            if ($kind === null || !SmsReminderEvent::isDue($rule['send_at'], $now)) {
                continue;
            }

            $team = Uuid::fromString($rule['team_id']);
            $owner = $this->users->findById(Uuid::fromString($rule['owner_id']));
            if ($owner === null || !$owner->isActive() || !$owner->isAdmin() || !$this->memberships->isAdmin($owner->id(), $team)) {
                continue;
            }

            foreach ($this->memberships->ofTeam($team) as $membership) {
                $userId = $membership->userId();
                $user = $this->users->findById($userId);
                $phone = $user?->phoneNumber();
                if ($user === null || !$user->isActive() || $phone === null || trim($phone) === ''
                    || !$this->allowsSms($userId)
                    || ($kind === SmsReminderEvent::StreakAtRisk && !$this->notifications->wants($userId, NotificationEvent::streakAtRisk()))
                    || !$this->candidates->matches($kind, $team, $userId, $today)) {
                    continue;
                }

                ++$result['eligible'];
                if ($dryRun || !$this->store->claim($team, $userId, $kind->value, $day)) {
                    continue;
                }

                try {
                    $this->gateway->send(Recipient::phoneNumber($phone), NotificationMessage::create($rule['message']), NotificationChannel::sms());
                    $outcome = 'accepted';
                    ++$result['accepted'];
                } catch (\RuntimeException|\InvalidArgumentException $e) {
                    // A request interrupted after dispatch can still have reached SMSAPI. Do not retry.
                    $outcome = 'failed_or_unknown';
                    ++$result['failed'];
                    $this->logger->warning('Scheduled SMS not acknowledged by provider', ['event' => $kind->value]);
                }
                $this->store->outcome($team, $userId, $kind->value, $day, $outcome);
            }
        }

        return $result;
    }

    private function allowsSms(Uuid $userId): bool
    {
        return $this->settings->findByUserId($userId)
            ?->getPreferenceByType(PreferenceType::notifications())
            ?->isOptionEnabled('sms') ?? false;
    }
}
