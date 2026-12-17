<?php

declare(strict_types=1);

namespace App\Allowance\Application\Handler;

use App\Allowance\Application\Command\RemoveAllowanceRuleCommand;
use App\Allowance\Application\Service\FinancialWorkflowEvents;
use App\Allowance\Domain\Repository\AllowanceRuleRepositoryInterface;
use App\PointsManagement\Domain\ValueObject\AccountKind as PointsAccountKind;
use App\Shared\Domain\ValueObject\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RemoveAllowanceRuleHandler
{
    public function __construct(
        private AllowanceRuleRepositoryInterface $rules,
        private ?FinancialWorkflowEvents $workflowEvents = null,
    )
    {
    }

    public function __invoke(RemoveAllowanceRuleCommand $command): void
    {
        FinancialWorkflowEvents::atomic($this->workflowEvents, function () use ($command): void {
            $rule = $this->rules->find(
                Uuid::fromString($command->teamId),
                PointsAccountKind::from($command->pointsAccount)
            );

            if ($rule !== null) {
                $this->rules->remove($rule);
                if ($command->actorId !== null) {
                    $this->workflowEvents?->record('allowance.rule_removed', $rule->teamId(), Uuid::fromString($command->actorId));
                }
            }
        });
    }
}
