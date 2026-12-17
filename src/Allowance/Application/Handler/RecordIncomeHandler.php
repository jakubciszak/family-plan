<?php

declare(strict_types=1);

namespace App\Allowance\Application\Handler;

use App\Allowance\Application\Command\RecordIncomeCommand;
use App\Allowance\Application\Service\FinancialWorkflowEvents;
use App\Allowance\Application\Service\BookingDay;
use App\Allowance\Domain\Service\MoneyLedger;
use App\Allowance\Domain\ValueObject\AccountRef;
use App\Allowance\Domain\ValueObject\Money;
use App\Allowance\Domain\ValueObject\TransactionType;
use App\Shared\Domain\ValueObject\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordIncomeHandler
{
    public function __construct(
        private MoneyLedger $ledger,
        private ?FinancialWorkflowEvents $workflowEvents = null,
    ) {
    }

    public function __invoke(RecordIncomeCommand $command): void
    {
        FinancialWorkflowEvents::atomic($this->workflowEvents, function () use ($command): void {
            $owner = Uuid::fromString($command->userId);
            $this->ledger->transfer(
                $owner,
                AccountRef::income(),
                AccountRef::available(),
                Money::fromMinorUnits($command->amount),
                TransactionType::INCOME,
                $command->description,
                Uuid::fromString($command->id),
                BookingDay::from($command->on)
            );
            $this->workflowEvents?->recordPrivate('allowance.income_recorded', $owner);
        });
    }
}
