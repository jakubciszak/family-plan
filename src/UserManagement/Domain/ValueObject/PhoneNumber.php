<?php

declare(strict_types=1);

namespace App\UserManagement\Domain\ValueObject;

final class PhoneNumber
{
    /** Normalize a Polish local number or an international number with explicit country code. */
    public static function normalize(string $input): string
    {
        $number = str_replace([' ', '(', ')', '-'], '', trim($input));
        if (preg_match('/^[1-9][0-9]{8}$/D', $number)) {
            return '+48' . $number;
        }

        if (str_starts_with($number, '00')) {
            $number = '+' . substr($number, 2);
        }

        if (!preg_match('/^\+[1-9][0-9]{8,14}$/D', $number)) {
            throw new \InvalidArgumentException('Invalid phone number format.');
        }

        return $number;
    }
}
