<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * @phpstan-type ShiftBreak array{offset: int, minutes: int, paid: bool}
 * @phpstan-type ShiftInterval array{start: DateTimeImmutable, end: DateTimeImmutable, breaks: list<array{start: DateTimeImmutable, end: DateTimeImmutable, paid: bool}>}
 */
final readonly class ShiftPattern
{
    public const string DefaultTimezone = 'Asia/Manila';

    public const array HolidayRestDayOptions = [
        'both' => 'Report both',
        'holiday' => 'Classify as holiday',
        'rest_day' => 'Classify as rest day',
    ];

    private int $startMinute;

    private int $duration;

    /** @var list<ShiftBreak> */
    private array $breaks;

    /**
     * @param  list<int>  $workingDays  ISO weekdays on the attributed work date
     * @param  list<ShiftBreak>  $breaks  Wall-clock minutes relative to the local shift start
     */
    public function __construct(
        private string $timezone,
        string $startsAt,
        string $endsAt,
        private bool $endsNextDay,
        private string $workDateAttribution,
        private array $workingDays,
        array $breaks,
    ) {
        $this->startMinute = self::minutes($startsAt);
        $this->duration = self::minutes($endsAt) - $this->startMinute + ($endsNextDay ? 1440 : 0);

        if ($this->duration <= 0 || $this->duration >= 1440) {
            throw new InvalidArgumentException('A shift must last less than 24 hours and explicitly indicate an end after midnight.');
        }

        usort($breaks, fn (array $first, array $second): int => $first['offset'] <=> $second['offset']);
        $previousEnd = 0;
        foreach ($breaks as $break) {
            $end = $break['offset'] + $break['minutes'];
            if ($break['offset'] < $previousEnd || $break['minutes'] <= 0 || $end > $this->duration) {
                throw new InvalidArgumentException('Breaks must fit within the shift and cannot overlap.');
            }
            $previousEnd = $end;
        }

        if (array_sum(array_column($breaks, 'minutes')) >= $this->duration) {
            throw new InvalidArgumentException('A shift must include working time outside its breaks.');
        }

        $this->breaks = $breaks;
    }

    public function isRestDay(DateTimeImmutable $workDate): bool
    {
        return ! in_array((int) $workDate->format('N'), $this->workingDays, true);
    }

    /**
     * The argument is a civil date encoded at UTC midnight. Times are half-open.
     * At offset changes, repeated wall times use their first occurrence and skipped
     * wall times resolve to the transition instant.
     *
     * @return ShiftInterval|null
     */
    public function interval(DateTimeImmutable $workDate): ?array
    {
        if ($this->isRestDay($workDate)) {
            return null;
        }

        $zone = new DateTimeZone($this->timezone);
        $startDay = $this->endsNextDay && $this->workDateAttribution === 'end'
            ? $workDate->modify('-1 day')
            : $workDate;
        $wallStart = $startDay->getTimestamp() + $this->startMinute * 60;
        $start = self::wallInstant($wallStart, $zone);
        $end = self::wallInstant($wallStart + $this->duration * 60, $zone);

        if ($start >= $end) {
            return null;
        }

        $breaks = [];
        foreach ($this->breaks as $break) {
            $breakStart = self::wallInstant($wallStart + $break['offset'] * 60, $zone);
            $breakEnd = self::wallInstant($wallStart + ($break['offset'] + $break['minutes']) * 60, $zone);
            if ($breakStart < $breakEnd) {
                $breaks[] = ['start' => $breakStart, 'end' => $breakEnd, 'paid' => $break['paid']];
            }
        }

        return ['start' => $start, 'end' => $end, 'breaks' => $breaks];
    }

    public static function workDate(string $date): DateTimeImmutable
    {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Work dates must be valid dates in YYYY-MM-DD format.');
        }

        return $day;
    }

    private static function minutes(string $time): int
    {
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1) {
            throw new InvalidArgumentException('Use a local time in HH:MM format.');
        }

        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3);
    }

    private static function wallInstant(int $wallTime, DateTimeZone $zone): DateTimeImmutable
    {
        $transitions = $zone->getTransitions($wallTime - 172800, $wallTime + 172800) ?: [
            ['ts' => $wallTime, 'offset' => $zone->getOffset(new DateTimeImmutable("@{$wallTime}"))],
        ];
        $offsets = array_unique(array_column($transitions, 'offset'));

        $candidates = [];
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($wallTime - $offset)))->setTimezone($zone);
            if ($candidate->getOffset() === $offset) {
                $candidates[] = $candidate;
            }
        }

        if ($candidates !== []) {
            return min($candidates);
        }

        foreach ($transitions as $index => $transition) {
            $previous = $transitions[$index - 1]['offset'] ?? $transition['offset'];
            if ($wallTime >= $transition['ts'] + $previous && $wallTime < $transition['ts'] + $transition['offset']) {
                return (new DateTimeImmutable('@'.$transition['ts']))->setTimezone($zone);
            }
        }

        throw new InvalidArgumentException('The local time could not be resolved.');
    }
}
