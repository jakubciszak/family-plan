<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Entity;

use App\TeamManagement\Domain\Entity\Team;
use App\UserManagement\Domain\Entity\User;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'sms_reminder_attempts')]
#[ORM\Index(name: 'idx_sms_reminder_day', columns: ['local_day'])]
#[ORM\UniqueConstraint(name: 'uniq_sms_reminder_user_event_day', columns: ['user_id', 'event', 'local_day'])]
final class SmsReminderAttempt
{
    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: Team::class)]
        #[ORM\JoinColumn(name: 'team_id', nullable: false, onDelete: 'CASCADE')]
        private Team $team,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Id]
        #[ORM\Column(length: 32)]
        private string $event,
        #[ORM\Id]
        #[ORM\Column(type: 'date_immutable')]
        private DateTimeImmutable $localDay,
        #[ORM\Column(length: 24)]
        private string $outcome,
        #[ORM\Column]
        private DateTimeImmutable $recordedAt,
    ) {
    }
}
