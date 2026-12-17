<?php

declare(strict_types=1);

namespace App\TaskManagement\Application\StatusChangeRule\Handler;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Application\StatusChangeRule\Command\UpdateStatusChangeRuleCommand;
use App\TaskManagement\Domain\Repository\StatusChangeRuleRepositoryInterface;
use App\TaskManagement\Domain\ValueObject\StatusChangeConditionConfig;
use App\TaskManagement\Domain\ValueObject\StatusChangeConditionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class UpdateStatusChangeRuleHandler
{
    public function __construct(
        private StatusChangeRuleRepositoryInterface $repository,
        private ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    public function __invoke(UpdateStatusChangeRuleCommand $command): void
    {
        $rule = $this->repository->findById(Uuid::fromString($command->id));

        if (!$rule) {
            throw new \DomainException('Status change rule not found');
        }

        $config = StatusChangeConditionConfig::fromInput(
            StatusChangeConditionType::from($command->conditionType),
            $command->conditionConfig,
        );
        if ($rule->name() === $command->name && $rule->description() === $command->description
            && $rule->config()->toArray() === $config->toArray()) {
            return;
        }

        WorkflowPeopleEvents::during($this->workflowEvents, function () use ($rule, $command, $config): void {
            $rule->update($command->name, $command->description, $config);
            $this->repository->save($rule);
            $this->workflowEvents?->forActor('status_rule.updated', $rule->teamId());
        });
    }
}
