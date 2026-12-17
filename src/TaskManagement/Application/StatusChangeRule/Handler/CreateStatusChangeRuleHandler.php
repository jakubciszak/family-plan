<?php

declare(strict_types=1);

namespace App\TaskManagement\Application\StatusChangeRule\Handler;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Application\StatusChangeRule\Command\CreateStatusChangeRuleCommand;
use App\TaskManagement\Domain\Entity\StatusChangeRule;
use App\TaskManagement\Domain\Repository\StatusChangeRuleRepositoryInterface;
use App\TaskManagement\Domain\ValueObject\StatusChangeConditionType;
use App\TaskManagement\Domain\ValueObject\StatusChangeConditionConfig;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class CreateStatusChangeRuleHandler
{
    public function __construct(
        private StatusChangeRuleRepositoryInterface $repository,
        private ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    public function __invoke(CreateStatusChangeRuleCommand $command): void
    {
        $config = StatusChangeConditionConfig::fromInput(
            StatusChangeConditionType::from($command->conditionType),
            $command->conditionConfig
        );

        $rule = StatusChangeRule::create(
            Uuid::fromString($command->id),
            Uuid::fromString($command->teamId),
            Uuid::fromString($command->taskTemplateId),
            $command->name,
            $command->description,
            $config
        );

        WorkflowPeopleEvents::during($this->workflowEvents, function () use ($rule): void {
            $this->repository->save($rule);
            $this->workflowEvents?->forActor('status_rule.created', $rule->teamId());
        });
    }
}
