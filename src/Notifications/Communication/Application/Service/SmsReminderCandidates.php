<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Application\Service;

use App\Notifications\Communication\Domain\ValueObject\SmsReminderEvent;
use App\Party\Application\Service\PartyResponsibilities;
use App\Party\Domain\ValueObject\ResponsibilityType;
use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Application\Service\TaskTypePool;
use App\TaskManagement\Domain\Repository\BonusPointsRuleRepositoryInterface;
use App\TaskManagement\Domain\Repository\TaskExecutionRepositoryInterface;
use App\TaskManagement\Domain\Repository\TaskTemplateRepositoryInterface;
use App\TaskManagement\Domain\Service\StreakAtRisk;
use App\TaskManagement\Domain\Service\StreakDailyPoints;
use App\TaskManagement\Domain\ValueObject\ExecutionStatus;
use App\TaskManagement\Domain\ValueObject\RuleType;
use DateTimeImmutable;

final readonly class SmsReminderCandidates
{
    public function __construct(
        private TaskExecutionRepositoryInterface $executions,
        private TaskTemplateRepositoryInterface $templates,
        private TaskTypePool $pool,
        private BonusPointsRuleRepositoryInterface $bonusRules,
        private StreakDailyPoints $points,
        private PartyResponsibilities $responsibilities,
    ) {
    }

    public function matches(SmsReminderEvent $event, Uuid $team, Uuid $user, DateTimeImmutable $today): bool
    {
        $doneToday = false;
        foreach ($this->executions->findByAssignedUser($user) as $execution) {
            $templateId = $execution->taskTemplateId();
            if ($templateId === null || !$this->templates->findById($templateId)?->teamId()?->equals($team)) {
                continue;
            }

            if ($event === SmsReminderEvent::OpenChores && $execution->isOpen()
                && $execution->scheduledFor()->format('Y-m-d') === $today->format('Y-m-d')) {
                return true;
            }

            if (in_array($execution->status(), [ExecutionStatus::COMPLETED, ExecutionStatus::APPROVED], true)
                && $execution->earnedOn()->format('Y-m-d') === $today->format('Y-m-d')) {
                $doneToday = true;
            }
        }

        // Do not nudge someone who already marked a task done today, even if it is waiting for approval.
        return !$doneToday && match ($event) {
            SmsReminderEvent::OpenChores => false,
            SmsReminderEvent::AvailableTask => $this->hasAvailableTask($team, $user, $today),
            SmsReminderEvent::StreakAtRisk => $this->streakIsAtRisk($team, $user, $today),
        };
    }

    public function completedToday(Uuid $team, Uuid $user, DateTimeImmutable $today): bool
    {
        foreach ($this->executions->findByAssignedUser($user) as $execution) {
            $template = $execution->taskTemplateId();
            if ($template !== null && $this->templates->findById($template)?->teamId()?->equals($team)
                && in_array($execution->status(), [ExecutionStatus::COMPLETED, ExecutionStatus::APPROVED], true)
                && $execution->earnedOn()->format('Y-m-d') === $today->format('Y-m-d')) {
                return true;
            }
        }

        return false;
    }

    private function hasAvailableTask(Uuid $team, Uuid $user, DateTimeImmutable $today): bool
    {
        if (!$this->responsibilities->partyMay($user, ResponsibilityType::takeTask(), $team)) {
            return false;
        }

        foreach ($this->templates->findActive() as $template) {
            if ($template->teamId()?->equals($team)
                && ($template->assignedUserId() === null || $template->assignedUserId()->equals($user))
                && $this->pool->hasRoomForAnother($template, $today)) {
                return true;
            }
        }

        return false;
    }

    private function streakIsAtRisk(Uuid $team, Uuid $user, DateTimeImmutable $today): bool
    {
        foreach ($this->bonusRules->findActiveByTeamId($team) as $rule) {
            $config = $rule->config();
            if ($config->type() !== RuleType::CONSECUTIVE_DAYS) {
                continue;
            }

            // This is the same scoring rule and earned-day semantics used by the app's streak display.
            $counted = $this->points->perDay($config, $user, new DateTimeImmutable('1970-01-01'), $today->modify('+1 day'));
            if (StreakAtRisk::days($counted, $config->pointsPerDay() ?? 1, $today, $config->requiredDays()) > 0) {
                return true;
            }
        }

        return false;
    }
}
