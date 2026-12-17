<?php

declare(strict_types=1);

namespace App\Allowance\Application\Service;

use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Exception\UnauthorizedTeamActionException;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use App\UserManagement\Domain\ValueObject\Email;

final readonly class AllowanceAccess
{
    public function __construct(
        private UserRepositoryInterface $users,
        private Households $households
    ) {
    }

    public function callerFrom(string $email): Uuid
    {
        return $this->users->findByEmail(Email::fromString($email))->id();
    }

    /**
     * The member being looked at: yourself, or someone whose team you administer.
     */
    public function inspected(Uuid $caller, ?string $wanted): Uuid
    {
        if ($wanted === null || $wanted === $caller->value()) {
            return $caller;
        }

        $member = Uuid::fromString($wanted);

        if ($this->households->sharedWithAdmin($caller, $member) === null) {
            throw new UnauthorizedTeamActionException('Only an admin of their team looks after another member');
        }

        return $member;
    }

    public function adminTeamFor(Uuid $caller, Uuid $member): Uuid
    {
        $teamId = $this->households->sharedWithAdmin($caller, $member);

        if ($teamId === null) {
            throw new UnauthorizedTeamActionException('Only an admin of their team settles a week for a member');
        }

        return $teamId;
    }

    /** Do not route a legacy payout to an arbitrary group when both parties share several groups. */
    public function payoutTeamFor(Uuid $caller, Uuid $member, ?Uuid $requested): ?Uuid
    {
        if ($requested !== null) {
            $this->assertTeamAdminFor($caller, $member, $requested);
            return $requested;
        }

        $teams = $this->households->teamsSharedWithAdmin($caller, $member);
        if ($teams === []) {
            throw new UnauthorizedTeamActionException('Only an admin of their team can offer a payout');
        }

        return count($teams) === 1 ? $teams[0] : null;
    }

    public function assertTeamAdminFor(Uuid $caller, Uuid $member, Uuid $team): void
    {
        if (!$this->households->isAdminFor($caller, $member, $team)) {
            throw new UnauthorizedTeamActionException('Only an admin of the issuing team can perform this action');
        }
    }

    public function assertSelf(Uuid $caller, Uuid $owner): void
    {
        if (!$caller->equals($owner)) {
            throw new UnauthorizedTeamActionException('Only the owner of the money decides about it');
        }
    }
}
