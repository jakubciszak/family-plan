<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\Entity;

use App\TeamManagement\Domain\Entity\Team;
use App\UserManagement\Domain\Entity\User;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'guardian_sms_grants')]
#[ORM\Index(name: 'idx_guardian_sms_child', columns: ['child_id'])]
#[ORM\Index(name: 'idx_guardian_sms_guardian', columns: ['guardian_id'])]
class GuardianSmsGrant
{
    private function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: Team::class)]
        #[ORM\JoinColumn(name: 'team_id', nullable: false, onDelete: 'CASCADE')]
        private Team $team,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'guardian_id', nullable: false, onDelete: 'CASCADE')]
        private User $guardian,
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: User::class)]
        #[ORM\JoinColumn(name: 'child_id', nullable: false, onDelete: 'CASCADE')]
        private User $child,
        #[ORM\Column(length: 36)]
        private string $guardianMembershipId,
        #[ORM\Column(length: 36)]
        private string $childMembershipId,
        #[ORM\Column]
        private DateTimeImmutable $expiresAt,
        #[ORM\Column(options: ['default' => false])]
        private bool $required,
        #[ORM\Column(length: 64, nullable: true)]
        private ?string $phoneFingerprint,
    ) {
    }
}
