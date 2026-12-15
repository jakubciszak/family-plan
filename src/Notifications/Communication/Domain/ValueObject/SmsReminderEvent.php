<?php

declare(strict_types=1);

namespace App\Notifications\Communication\Domain\ValueObject;

use DateTimeImmutable;

enum SmsReminderEvent: string
{
    case OpenChores = 'open_chores';
    case AvailableTask = 'available_task';
    case StreakAtRisk = 'streak_at_risk';

    public function defaultMessage(): string
    {
        return match ($this) {
            self::OpenChores => 'Family Plan: masz jeszcze otwarte zadanie zaplanowane na dziś.',
            self::AvailableTask => 'Family Plan: jest dziś dostępne zadanie. Zobacz, czy masz ochotę je wykonać.',
            self::StreakAtRisk => 'Family Plan: Twoja seria jest zagrożona. Sprawdź dziś zadania, które się do niej liczą.',
        };
    }

    /** The scheduler never replays missed messages outside this window. */
    public static function isDue(string $time, DateTimeImmutable $now): bool
    {
        $at = (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
        $minute = (int) $now->format('G') * 60 + (int) $now->format('i');

        return $minute >= $at && $minute < min($at + 15, 22 * 60);
    }
}
