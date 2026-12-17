<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Application\Service;

use App\Notifications\Application\Port\ActorProviderInterface;
use App\Notifications\Communication\Infrastructure\Persistence\WorkflowEventOutbox;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\UserManagement\Domain\Repository\UserRepositoryInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Psr\Log\LoggerInterface;

final readonly class WorkflowPeopleEvents
{
    public function __construct(
        private Connection $db,
        private WorkflowEventOutbox $outbox,
        private TeamMembershipRepositoryInterface $memberships,
        private UserRepositoryInterface $users,
        private ActorProviderInterface $actors,
        private LoggerInterface $logger,
    ) {
    }

    /** @template T @param callable(): T $operation @return T */
    public static function during(?self $events, callable $operation): mixed
    {
        return $events === null ? $operation() : $events->db->transactional($operation);
    }

    public function forMember(string $code, Uuid $team, Uuid $recipient, ?Uuid $excludedDraft = null): void
    {
        if ($this->memberships->isMember($recipient, $team) && $this->users->findById($recipient)?->isActive()) {
            $this->outbox->record($code, $team, $recipient, $excludedDraft);
        }
    }

    /** Personal account activity has no explicit team; only route it when one team is unambiguous. */
    public function forSelf(string $code, Uuid $user): void
    {
        if (!$this->users->findById($user)?->isActive()) {
            return;
        }

        $teams = [];
        foreach ($this->memberships->ofUser($user) as $membership) {
            $team = $membership->teamId();
            $teams[$team->value()] = $team;
        }
        if (count($teams) === 1) {
            $this->outbox->record($code, reset($teams), $user);
        }
    }

    public function sessionEvent(string $code, Uuid $user): void
    {
        // Workflow bookkeeping must never deny a successful authentication or sign-out.
        try {
            self::during($this, fn () => $this->forSelf($code, $user));
        } catch (\RuntimeException|\Doctrine\DBAL\Exception $e) {
            $this->logger->warning('Account workflow event could not be recorded', ['event' => $code, 'error_type' => $e::class]);
        }
    }

    public function lockNotificationReader(Uuid $user): void
    {
        if ($this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->db->fetchOne('SELECT id FROM users WHERE id=? FOR UPDATE', [$user->value()]);
        }
    }

    public function forActor(string $code, Uuid $team): void
    {
        $actor = $this->actors->currentActorId();
        if ($actor !== null) {
            $this->forMember($code, $team, $actor);
        }
    }

    public function forOwner(string $code, Uuid $owner): void
    {
        if ($this->users->findById($owner)?->isActive()) {
            $this->outbox->recordForOwner($code, $owner);
        }
    }

    public function forActingOwner(string $code): void
    {
        $actor = $this->actors->currentActorId();
        if ($actor !== null) {
            $this->forOwner($code, $actor);
        }
    }

    public function lockWorkflowDraft(Uuid $team, Uuid $id): void
    {
        if ($this->db->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->db->fetchOne(
                'SELECT id FROM communication_workflow_drafts WHERE team_id=? AND id=? FOR UPDATE',
                [$team->value(), $id->value()],
            );
        }
    }
}
