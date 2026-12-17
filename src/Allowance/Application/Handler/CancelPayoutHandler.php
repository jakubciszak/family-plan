<?php

declare(strict_types=1);

namespace App\Allowance\Application\Handler;

use App\Allowance\Application\Command\CancelPayoutCommand;
use App\Allowance\Application\Service\FinancialWorkflowEvents;
use App\Allowance\Domain\Repository\PayoutRepositoryInterface;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class CancelPayoutHandler
{
    public function __construct(
        private PayoutRepositoryInterface $payouts,
        private ClockInterface $clock,
        private ?FinancialWorkflowEvents $workflowEvents = null,
    ) {
    }

    public function __invoke(CancelPayoutCommand $command): void
    {
        FinancialWorkflowEvents::atomic($this->workflowEvents, function () use ($command): void {
            $payout = $this->payouts->find(Uuid::fromString($command->payoutId), forSettlement: $this->workflowEvents !== null);

            if ($payout === null) {
                throw new \DomainException('No such payout');
            }

            $payout->cancel($this->clock);

            $this->payouts->save($payout);
            $this->workflowEvents?->record('allowance.payout_cancelled', $payout->teamId(), $payout->userId());
        });
    }
}
