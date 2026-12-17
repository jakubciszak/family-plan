<?php

declare(strict_types=1);

namespace App\TaskManagement\Application\BonusRule\Handler;

use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Application\BonusRule\Command\UpdateBonusPointsRuleCommand;
use App\Allowance\Application\Service\FinancialWorkflowEvents;
use App\TaskManagement\Domain\Repository\BonusPointsRuleRepositoryInterface;
use App\TaskManagement\Domain\ValueObject\Points;
use App\TaskManagement\Domain\ValueObject\RuleConfig;
use App\TaskManagement\Domain\ValueObject\RuleType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use InvalidArgumentException;

#[AsMessageHandler]
final readonly class UpdateBonusPointsRuleHandler
{
    public function __construct(
        private BonusPointsRuleRepositoryInterface $repository,
        private ?FinancialWorkflowEvents $workflowEvents = null,
    ) {
    }

    public function __invoke(UpdateBonusPointsRuleCommand $command): void
    {
        FinancialWorkflowEvents::atomic($this->workflowEvents, function () use ($command): void {
            $rule = $this->repository->findById(Uuid::fromString($command->id));

            if ($rule === null) {
                throw new InvalidArgumentException("Rule not found: {$command->id}");
            }

            $rule->update(
                $command->name,
                $command->description,
                Points::fromInt($command->bonusPoints),
                RuleConfig::fromInput(RuleType::from($command->ruleType), $command->ruleConfig)
            );

            $this->repository->save($rule);
            if ($command->actorId !== null) {
                $this->workflowEvents?->record('bonus_rule.updated', $rule->teamId(), Uuid::fromString($command->actorId));
            }
        });
    }
}
