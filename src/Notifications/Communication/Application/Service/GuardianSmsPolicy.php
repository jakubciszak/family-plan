<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Application\Service;

use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserSettings\Domain\Repository\UserSettingsRepositoryInterface;
use App\UserSettings\Domain\ValueObject\PreferenceType;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class GuardianSmsPolicy
{
    public function __construct(
        private Connection $db,
        private TeamMembershipRepositoryInterface $memberships,
        private UserRepositoryInterface $users,
        private UserSettingsRepositoryInterface $settings,
        private ClockInterface $clock,
        #[Autowire('%kernel.secret%')] private string $fingerprintKey,
        private ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    /** Operator-only provisioning, after independently verifying guardianship. */
    public function grant(Uuid $team, Uuid $guardian, Uuid $child, DateTimeImmutable $expiresAt): void
    {
        $pair = $this->pair($team, $guardian, $child);
        if ($pair === null || $expiresAt <= $this->clock->now()) {
            throw new InvalidArgumentException('Use an active group administrator, active child member and a future expiry.');
        }

        $this->db->executeStatement(
            'INSERT INTO guardian_sms_grants (team_id, guardian_id, child_id, guardian_membership_id, child_membership_id, expires_at, required)
             VALUES (?, ?, ?, ?, ?, ?, FALSE)
             ON CONFLICT (team_id, guardian_id, child_id) DO UPDATE SET
                 guardian_membership_id=EXCLUDED.guardian_membership_id, child_membership_id=EXCLUDED.child_membership_id,
                 expires_at=EXCLUDED.expires_at, required=FALSE, phone_fingerprint=NULL',
            [$team->value(), $guardian->value(), $child->value(), ...$pair, $this->utc($expiresAt)]
        );
    }

    public function revoke(Uuid $team, Uuid $guardian, Uuid $child): void
    {
        $this->db->executeStatement('DELETE FROM guardian_sms_grants WHERE team_id=? AND guardian_id=? AND child_id=?',
            [$team->value(), $guardian->value(), $child->value()]);
    }

    /** @return array<string, bool> The current guardian's controls only, indexed by child account ID. */
    public function controls(Uuid $team, Uuid $guardian): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM guardian_sms_grants WHERE team_id=? AND guardian_id=? AND expires_at>?',
            [$team->value(), $guardian->value(), $this->now()]
        );
        $result = [];
        foreach ($rows as $row) {
            if ($this->current($row)) {
                $result[$row['child_id']] = in_array($row['required'], [true, 1, '1', 't', 'true'], true) && $this->matchesPhone($row);
            }
        }

        return $result;
    }

    public function setRequired(Uuid $team, Uuid $guardian, Uuid $child, bool $required): bool
    {
        $pair = $this->pair($team, $guardian, $child);
        if ($pair === null || $this->db->fetchOne(
            'SELECT 1 FROM guardian_sms_grants WHERE team_id=? AND guardian_id=? AND child_id=?
             AND guardian_membership_id=? AND child_membership_id=? AND expires_at>?',
            [$team->value(), $guardian->value(), $child->value(), ...$pair, $this->now()]
        ) === false) {
            return false;
        }

        $fingerprint = $required ? $this->phoneFingerprint($child) : null;
        if ($required && $fingerprint === null) {
            throw new InvalidArgumentException('A saved recipient phone number is required.');
        }

        return WorkflowPeopleEvents::during($this->workflowEvents, function () use ($team, $guardian, $child, $required, $fingerprint, $pair): bool {
            $changed = $this->db->executeStatement(
                'UPDATE guardian_sms_grants SET required=?, phone_fingerprint=? WHERE team_id=? AND guardian_id=? AND child_id=?
                 AND guardian_membership_id=? AND child_membership_id=? AND expires_at>?
                 AND (required IS DISTINCT FROM ? OR phone_fingerprint IS DISTINCT FROM ?)',
                [$required, $fingerprint, $team->value(), $guardian->value(), $child->value(), ...$pair, $this->now(), $required, $fingerprint],
                [
                    0 => ParameterType::BOOLEAN, 1 => $fingerprint === null ? ParameterType::NULL : ParameterType::STRING,
                    8 => ParameterType::BOOLEAN, 9 => $fingerprint === null ? ParameterType::NULL : ParameterType::STRING,
                ],
            ) === 1;
            if ($changed) {
                $this->workflowEvents?->forMember('sms.guardian_requirement_changed', $team, $child);
                return true;
            }

            // Treat a replay with the existing value as success, but not a grant which expired or disappeared.
            return $this->db->fetchOne(
                'SELECT 1 FROM guardian_sms_grants WHERE team_id=? AND guardian_id=? AND child_id=?
                 AND guardian_membership_id=? AND child_membership_id=? AND expires_at>?',
                [$team->value(), $guardian->value(), $child->value(), ...$pair, $this->now()],
            ) !== false;
        });
    }

    public function requires(Uuid $child, ?Uuid $team = null, ?Uuid $guardian = null): bool
    {
        $sql = 'SELECT * FROM guardian_sms_grants WHERE child_id=? AND required=TRUE AND expires_at>?';
        $params = [$child->value(), $this->now()];
        if ($team !== null) {
            $sql .= ' AND team_id=?';
            $params[] = $team->value();
        }
        if ($guardian !== null) {
            $sql .= ' AND guardian_id=?';
            $params[] = $guardian->value();
        }
        foreach ($this->db->fetchAllAssociative($sql, $params) as $row) {
            if ($this->current($row) && $this->matchesPhone($row)) {
                return true;
            }
        }

        return false;
    }

    public function optedIn(Uuid $child): bool
    {
        return $this->settings->findByUserId($child)?->getPreferenceByType(PreferenceType::notifications())
            ?->isOptionEnabled('sms') ?? false;
    }

    /** @return list<string>|null Membership IDs prevent old grants from reviving on re-join. */
    private function pair(Uuid $team, Uuid $guardian, Uuid $child): ?array
    {
        if ($guardian->equals($child)) {
            return null;
        }
        $adultMember = $this->memberships->find($team, $guardian);
        $childMember = $this->memberships->find($team, $child);
        if (!$adultMember?->isAdmin() || !$childMember?->role()->isMember()) {
            return null;
        }
        $childUser = $this->users->findById($child);
        if (!$this->users->findById($guardian)?->isActive() || !$childUser?->isActive() || $childUser->isAdmin()) {
            return null;
        }

        return [$adultMember->id()->value(), $childMember->id()->value()];
    }

    private function current(array $row): bool
    {
        return $this->pair(Uuid::fromString($row['team_id']), Uuid::fromString($row['guardian_id']), Uuid::fromString($row['child_id']))
            === [$row['guardian_membership_id'], $row['child_membership_id']];
    }

    private function matchesPhone(array $row): bool
    {
        $current = $this->phoneFingerprint(Uuid::fromString($row['child_id']));

        return is_string($row['phone_fingerprint']) && $current !== null && hash_equals($row['phone_fingerprint'], $current);
    }

    private function phoneFingerprint(Uuid $child): ?string
    {
        $phone = $this->users->findById($child)?->phoneNumber();

        return $phone === null || trim($phone) === '' ? null : hash_hmac('sha256', 'guardian-sms:' . $child->value() . ':' . $phone, $this->fingerprintKey);
    }

    private function now(): string
    {
        return $this->utc($this->clock->now());
    }

    private function utc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
