<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Application\Service;

use App\Notifications\Application\Service\NotificationFacade;
use App\Notifications\Communication\Domain\ValueObject\NotificationChannels;
use App\Notifications\Communication\Domain\ValueObject\SmsReminderEvent;
use App\Notifications\Communication\Domain\Workflow\EventWorkflow;
use App\Notifications\Communication\Domain\Workflow\WorkflowDraft;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowEventOutbox;
use App\Notifications\Domain\ValueObject\DeliveryParameters;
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
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EventWorkflowRunner
{
    public function __construct(
        private WorkflowEventOutbox $outbox,
        private ClockInterface $clock,
        private TeamMembershipRepositoryInterface $memberships,
        private UserRepositoryInterface $users,
        private UserSettingsRepositoryInterface $settings,
        private SmsReminderCandidates $candidates,
        private GuardianSmsPolicy $guardianSms,
        private SmsApiAdapter $sms,
        private NotificationFacade $notifications,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
        #[Autowire('%env(bool:SMS_REMINDERS_ENABLED)%')] private bool $smsEnabled,
    ) {
    }

    /** @return array{dispatched: int, skipped: int, failed: int} */
    public function run(): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('Europe/Warsaw'));
        $result = ['dispatched' => 0, 'skipped' => 0, 'failed' => 0];
        try {
            if ($now->format('H:i') === '12:00') {
                $this->outbox->purge($now);
            }
            $jobs = $this->outbox->pending($now);
        } catch (TableNotFoundException) {
            // The independently started cron service may precede the additive migration.
            return $result;
        }
        foreach ($jobs as $candidate) {
            $this->em->clear();
            $job = $this->outbox->claim($candidate['id'], $this->clock->now());
            if ($job === null) {
                continue;
            }

            try {
                $outcome = $this->dispatch($job, $now->setTime(0, 0)) ? 'dispatched' : 'skipped';
                ++$result[$outcome];
            } catch (\Throwable $error) {
                // Transport may have accepted the send before failing locally. Never replay a claim.
                $outcome = 'failed_or_unknown';
                ++$result['failed'];
                $this->logger->warning('Event workflow delivery not acknowledged', ['type' => $error::class]);
            }
            $this->outbox->finish($job['id'], $outcome);
        }

        return $result;
    }

    private function dispatch(array $job, DateTimeImmutable $today): bool
    {
        $team = Uuid::fromString($job['team_id']);
        $recipient = Uuid::fromString($job['recipient_id']);
        $owner = Uuid::fromString($job['owner_id']);
        $membership = $this->memberships->find($team, $recipient);
        $user = $this->users->findById($recipient);
        if ($membership === null || $membership->id()->value() !== $job['recipient_membership_id']
            || !$user?->isActive() || !$this->users->findById($owner)?->isActive()
            || !$this->memberships->isAdmin($owner, $team)) {
            return false;
        }

        $draft = WorkflowDraft::parse(json_decode($job['definition'], true, flags: JSON_THROW_ON_ERROR));
        $segments = isset($draft['graph'])
            ? array_column(array_filter($draft['graph']['nodes'], static fn (array $node): bool => $node['kind'] === 'segment'), 'value')
            : [$draft['segment']];
        $done = in_array('no_task_completed_today', $segments, true) && $this->candidates->completedToday($team, $recipient, $today);
        $facts = [
            'active' => true, 'completedToday' => (int) $done,
            'streakAtRisk' => in_array('streak_at_risk', $segments, true)
                && $this->candidates->matches(SmsReminderEvent::StreakAtRisk, $team, $recipient, $today),
            'openChores' => in_array('open_chores', $segments, true)
                && $this->candidates->matches(SmsReminderEvent::OpenChores, $team, $recipient, $today),
            'availableTask' => in_array('available_task', $segments, true)
                && $this->candidates->matches(SmsReminderEvent::AvailableTask, $team, $recipient, $today),
        ];
        $dispatched = false;
        foreach (EventWorkflow::actions($draft, $facts) as $action) {
            if ($action['channel'] === 'sms') {
                $phone = $user->phoneNumber();
                if (!$this->smsEnabled || !$this->sms->isConfigured() || $phone === null || trim($phone) === ''
                    || (!$this->guardianSms->requires($recipient, $team, $owner) && !$this->guardianSms->optedIn($recipient))
                    || !$this->outbox->claimDeliveryBudget($recipient, $today->format('Y-m-d'), 'sms')) {
                    continue;
                }
                $this->sms->send(Recipient::phoneNumber($phone), NotificationMessage::create($action['message']), NotificationChannel::sms());
            } else {
                if (!$this->wantsPush($recipient) || !$this->outbox->claimDeliveryBudget($recipient, $today->format('Y-m-d'), 'push')) {
                    continue;
                }
                $this->notifications->sendPush($recipient->value(), $action['message'], 'Family Plan', [
                    DeliveryParameters::NOTIFICATION_ID => $job['id'],
                    DeliveryParameters::TTL => 900,
                ]);
            }
            $dispatched = true;
        }

        return $dispatched;
    }

    private function wantsPush(Uuid $recipient): bool
    {
        $preference = $this->settings->findByUserId($recipient)?->getPreferenceByType(PreferenceType::notifications());
        foreach ($preference?->options() ?? [] as $option) {
            if ($option->name() === NotificationChannels::PUSH) {
                return $option->isEnabled();
            }
        }

        return NotificationChannels::isEnabledByDefaultForUser(NotificationChannels::PUSH);
    }
}
