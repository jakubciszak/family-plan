<?php

declare(strict_types=1);

namespace App\TaskManagement\Domain\Strategy;

use App\PointsManagement\Domain\Service\PointsLedger;
use App\PointsManagement\Domain\ValueObject\AccountKind;
use App\PointsManagement\Domain\ValueObject\EntrySource;
use App\Shared\Domain\ValueObject\Uuid;
use App\TaskManagement\Domain\Entity\TaskExecution;
use App\TaskManagement\Domain\Repository\TaskTemplateRepositoryInterface;

/**
 * Books the points of an approved execution on the user's task account.
 */
final readonly class ExecutionApprovalPointsAwardStrategy implements ExecutionPointsAwardStrategyInterface
{
    public function __construct(
        private PointsLedger $ledger,
        private ?TaskTemplateRepositoryInterface $templates = null,
    ) {
    }

    public function awardPoints(TaskExecution $execution, Uuid $userId): void
    {
        $points = $execution->points();

        if ($points === null) {
            throw new \DomainException('Task execution has no points assigned');
        }

        $name = $execution->name() ? $execution->name()->value() : 'Task execution';

        $templateId = $execution->taskTemplateId();
        $team = $templateId === null ? null : $this->templates?->findById($templateId)?->teamId();

        $this->ledger->post(
            $userId,
            AccountKind::TASKS,
            $points->value(),
            EntrySource::TASK_EXECUTION,
            sprintf('Task execution approved: %s', $name),
            $execution->id(),
            'execution',
            issuingTeam: $team,
        );
    }
}
