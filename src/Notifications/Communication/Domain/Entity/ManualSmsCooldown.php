<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Entity;

use App\UserManagement\Domain\Entity\User;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'sms_manual_cooldowns')]
class ManualSmsCooldown
{
    private function __construct(
        #[ORM\Id]
        #[ORM\OneToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'sender_id', nullable: false, onDelete: 'CASCADE')]
        private User $sender,
        #[ORM\Column(type: 'datetimetz_immutable')]
        private \DateTimeImmutable $eligibleAt,
    ) {
    }
}
