<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Entity;

use App\TeamManagement\Domain\Entity\Team;
use App\UserManagement\Domain\Entity\User;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'sms_reminder_rules')]
#[ORM\Index(name: 'idx_sms_reminder_owner', columns: ['owner_id'])]
final class SmsReminderRule
{
    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: Team::class)]
        #[ORM\JoinColumn(name: 'team_id', nullable: false, onDelete: 'CASCADE')]
        private Team $team,
        #[ORM\Id]
        #[ORM\Column(length: 32)]
        private string $event,
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'owner_id', nullable: false, onDelete: 'CASCADE')]
        private User $owner,
        #[ORM\Column(length: 5)]
        private string $sendAt,
        #[ORM\Column]
        private bool $enabled,
        #[ORM\Column(length: 160)]
        private string $message,
    ) {
    }
}
