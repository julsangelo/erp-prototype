<?php

namespace App\Support;

use DateTimeImmutable;
use Generator;

final class LeavePolicy
{
    public static function units(string $days): ?int
    {
        if (! preg_match('/\A(-?)([0-9]{1,5})(?:\.(0|00|5|50))?\z/', $days, $parts)) {
            return null;
        }

        $units = (int) $parts[2] * 2 + (int) str_starts_with($parts[3] ?? '', '5');

        return $units <= 20_000 ? ($parts[1] === '-' ? -$units : $units) : null;
    }

    /** @return Generator<int, DateTimeImmutable> */
    public static function cycles(DateTimeImmutable $from, DateTimeImmutable $through): Generator
    {
        for ($month = $from->modify('first day of this month'); $month <= $through; $month = $month->modify('first day of next month')) {
            if ($month >= $from) {
                yield $month;
            }
        }
    }

    public static function accruesOn(string $frequency, DateTimeImmutable $date): bool
    {
        return $date->format('d') === '01' && match ($frequency) {
            'monthly' => true,
            'annually' => $date->format('m') === '01',
            default => false,
        };
    }
}
