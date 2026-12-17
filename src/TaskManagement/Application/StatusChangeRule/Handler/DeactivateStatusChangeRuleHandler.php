<?php

declare(strict_types=1);

namespace App\TaskManagement\Application\StatusChangeRule\Handler;

use App\Notifications\Communication\Application\Service\WorkflowPeopleEvents;
use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Application\StatusChangeRule\Command\DeactivateStatusChangeRuleCommand;
use App\TaskManagement\Domain\Repository\StatusChangeRuleRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'command.bus')]
final readonly class DeactivateStatusChangeRuleHandler
{
    public function __construct(
        private StatusChangeRuleRepositoryInterface $repository,
        private ?WorkflowPeopleEvents $workflowEvents = null,
    ) {
    }

    public function __invoke(DeactivateStatusChangeRuleCommand $command): void
    {
        $rule = $this->repository->findById(Uuid::fromString($command->id));

        if (!$rule) {
            throw new \DomainException('Status change rule not found');
        }

        $changed = $rule->isActive();
        if (!$changed) {
            return;
        }
        WorkflowPeopleEvents::during($this->workflowEvents, function () use ($rule): void {
            $rule->deactivate();
            $this->repository->save($rule);
            $this->workflowEvents?->forActor('status_rule.deactivated', $rule->teamId());
        });
    }
}
