<?php

declare(strict_types=1);

namespace App\PointsManagement\Domain\Service;

use App\Notifications\Communication\Infrastructure\Persistence\WorkflowEventOutbox;
use App\PointsManagement\Domain\Entity\Account;
use App\PointsManagement\Domain\Entity\Entry;
use App\PointsManagement\Domain\Entity\UserWallet;
use App\PointsManagement\Domain\Repository\AccountRepositoryInterface;
use App\PointsManagement\Domain\Repository\EntryRepositoryInterface;
use App\PointsManagement\Domain\Repository\PointsWriteTransaction;
use App\PointsManagement\Domain\Repository\UserWalletRepositoryInterface;
use App\PointsManagement\Domain\ValueObject\AccountKind;
use App\PointsManagement\Domain\ValueObject\EntrySource;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Domain\ValueObject\Uuid;
use DateTimeImmutable;

final readonly class PointsLedger
{
    public function __construct(
        private AccountRepositoryInterface $accounts,
        private EntryRepositoryInterface $entries,
        private UserWalletRepositoryInterface $wallets,
        private ClockInterface $clock,
        private ?PointsWriteTransaction $transactions = null,
        private ?WorkflowEventOutbox $workflowEvents = null,
    ) {
    }

    public function post(
        Uuid $userId,
        AccountKind $kind,
        int $amount,
        EntrySource $source,
        string $description,
        ?Uuid $reference = null,
        ?string $periodKey = null,
        ?DateTimeImmutable $bookedAt = null,
        ?Uuid $issuingTeam = null,
    ): void {
        $this->write($userId, function () use ($userId, $kind, $amount, $source, $description, $reference, $periodKey, $bookedAt, $issuingTeam): void {
            $account = $this->accountFor($userId, $kind);
            if ($reference !== null && $periodKey !== null
                && $this->entries->existsFor($account->id(), $reference, $periodKey)) {
                return;
            }

            $this->record($userId, $account, Entry::record(
                Uuid::generate(), $account->id(), $amount, $source, $description,
                $bookedAt ?? $this->clock->now(), $reference, $periodKey, issuingTeamId: $issuingTeam,
            ));
            if ($issuingTeam !== null && $amount > 0) {
                $this->workflowEvents?->record('points.awarded', $issuingTeam, $userId);
            }
            if ($issuingTeam !== null && $source === EntrySource::ADJUSTMENT && $kind === AccountKind::BONUSES && $periodKey === 'taken-back') {
                $this->workflowEvents?->record('points.bonus_revoked', $issuingTeam, $userId);
            }
        });
    }

    /** Repeat a submitted deduction without booking it twice. */
    public function deduct(
        Uuid $userId,
        Uuid $teamId,
        Uuid $actor,
        Uuid $requestId,
        int $amount,
        string $reason,
        DateTimeImmutable $day,
        callable $beforeBooking,
    ): Entry {
        return $this->write($userId, function () use ($userId, $teamId, $actor, $requestId, $amount, $reason, $day, $beforeBooking): Entry {
            $account = $this->accountFor($userId, AccountKind::TASKS);
            $previous = $this->entries->find($requestId);
            if ($previous !== null) {
                if ($previous->belongsTo($account->id()) && $previous->source() === EntrySource::MANUAL_DEDUCTION
                    && $previous->issuingTeamId()?->equals($teamId) && $previous->recordedBy()?->equals($actor)
                    && $previous->amount() === $amount && $previous->description() === $reason) {
                    return $previous;
                }
                throw new \DomainException('deduction_conflict');
            }

            $beforeBooking();
            $entry = Entry::record(
                $requestId, $account->id(), $amount, EntrySource::MANUAL_DEDUCTION, $reason,
                $day, issuingTeamId: $teamId, recordedBy: $actor,
            );
            $this->record($userId, $account, $entry);
            $this->workflowEvents?->record('points.deducted', $teamId, $userId);

            return $entry;
        });
    }

    private function write(Uuid $userId, callable $operation): mixed
    {
        return $this->transactions === null ? $operation() : $this->transactions->forUser($userId, $operation);
    }

    private function record(Uuid $userId, Account $account, Entry $entry): void
    {
        $account->post($entry, $this->clock);
        $this->entries->save($entry);
        $this->accounts->save($account);
        $this->refreshSummary($userId, $entry->issuingTeamId());
    }

    /**
     * @param Uuid[]|null $teams null means the owner can see deductions from every group
     * @return Entry[]
     */
    public function deductions(Uuid $userId, DateTimeImmutable $from, DateTimeImmutable $to, ?array $teams = null): array
    {
        $teamIds = $teams === null ? null : array_map(static fn (Uuid $team) => $team->value(), $teams);

        return array_values(array_filter(
            $this->between($userId, $from, $to, [AccountKind::TASKS]),
            static fn (Entry $entry) => $entry->source() === EntrySource::MANUAL_DEDUCTION
                && ($teamIds === null || in_array($entry->issuingTeamId()?->value(), $teamIds, true)),
        ));
    }

    /** @param Uuid[]|null $teams */
    public function deductFromDays(array $points, Uuid $userId, DateTimeImmutable $from, DateTimeImmutable $to, ?array $teams = null): array
    {
        foreach ($this->deductions($userId, $from, $to, $teams) as $entry) {
            $day = $entry->bookedAt()->format('Y-m-d');
            $points[$day] = ($points[$day] ?? 0) + $entry->amount();
        }

        return $points;
    }

    /**
     * Books the opposite of a bonus entry, on the day that bonus was booked.
     * A bonus can be taken back only once; the rule that paid it will not pay it again.
     */
    public function takeBackBonus(Uuid $userId, Uuid $entryId): bool
    {
        $entry = $this->entries->find($entryId);
        $account = $this->accountFor($userId, AccountKind::BONUSES);

        if ($entry === null || !$entry->belongsTo($account->id())) {
            return false;
        }

        $this->post(
            $userId,
            AccountKind::BONUSES,
            -$entry->amount(),
            EntrySource::ADJUSTMENT,
            sprintf('Taken back: %s', $entry->description()),
            $entry->id(),
            'taken-back',
            $entry->bookedAt(),
            $entry->issuingTeamId(),
        );

        return true;
    }

    /**
     * @param AccountKind[] $kinds
     */
    public function sumBetween(Uuid $userId, DateTimeImmutable $from, DateTimeImmutable $to, array $kinds = []): int
    {
        return $this->entries->sumBetween($userId, $from, $to, $kinds ?: AccountKind::all());
    }

    /**
     * @param AccountKind[] $kinds
     * @return array<string, int>
     */
    public function perDayBetween(Uuid $userId, DateTimeImmutable $from, DateTimeImmutable $to, array $kinds = []): array
    {
        return $this->entries->perDayBetween($userId, $from, $to, $kinds ?: AccountKind::all());
    }

    /**
     * @param AccountKind[] $kinds
     * @return Entry[]
     */
    public function between(Uuid $userId, DateTimeImmutable $from, DateTimeImmutable $to, array $kinds = []): array
    {
        return $this->entries->between($userId, $from, $to, $kinds ?: AccountKind::all());
    }

    /**
     * @return array<string, int> balance per account kind
     */
    public function balances(Uuid $userId): array
    {
        $balances = [];

        foreach (AccountKind::all() as $kind) {
            $balances[$kind->value] = 0;
        }

        foreach ($this->accounts->ofUser($userId) as $account) {
            $balances[$account->kind()->value] = $account->balance()->value();
        }

        return $balances;
    }

    private function accountFor(Uuid $userId, AccountKind $kind): Account
    {
        $account = $this->accounts->find($userId, $kind);

        if ($account === null) {
            $account = Account::open(Uuid::generate(), $userId, $kind, $this->clock);
            $this->accounts->save($account);
        }

        return $account;
    }

    /**
     * The wallet is the summary account: its balance is the sum of the detail accounts.
     */
    private function refreshSummary(Uuid $userId, ?Uuid $issuingTeam): void
    {
        $total = array_sum($this->balances($userId));

        $wallet = $this->wallets->findByUserId($userId);

        $newWallet = $wallet === null;
        $wallet ??= UserWallet::create(Uuid::generate(), $userId, $this->clock);
        $wallet->summarise($total, $this->clock);
        $this->wallets->save($wallet);

        if ($newWallet && $issuingTeam !== null) {
            $this->workflowEvents?->record('points.wallet_created', $issuingTeam, $userId);
        }
    }
}
