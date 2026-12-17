<?php

declare(strict_types=1);

namespace App\TeamManagement\Application\Handler;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Shared\Domain\ValueObject\Uuid;
use App\TeamManagement\Application\Command\CreateTeamCommand;
use App\TeamManagement\Domain\Entity\Team;
use App\TeamManagement\Domain\Repository\TeamRepositoryInterface;
use App\TeamManagement\Domain\Repository\TeamMembershipRepositoryInterface;
use App\TeamManagement\Domain\ValueObject\TeamName;
use App\TeamManagement\Domain\ValueObject\TeamRole;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class CreateTeamHandler
{
    public function __construct(
        private readonly TeamRepositoryInterface $teamRepository,
        private readonly TeamMembershipRepositoryInterface $memberships,
        private readonly ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    public function __invoke(CreateTeamCommand $command): void
    {
        $teamId = Uuid::fromString($command->teamId);
        $createdBy = Uuid::fromString($command->createdBy);
        
        $team = Team::create(
            $teamId,
            TeamName::fromString($command->name),
            $command->description,
            $createdBy
        );
        
        WorkflowPeopleEvents::during($this->workflowEvents, function () use ($team, $teamId, $createdBy): void {
            $this->teamRepository->save($team);
            $this->memberships->join($teamId, $createdBy, TeamRole::admin());
            $this->workflowEvents?->forMember('team.created', $teamId, $createdBy);
        });
    }
}
