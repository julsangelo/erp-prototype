<?php

namespace App\Support;

/**
 * @phpstan-type Interval array{start: int, end: int}
 * @phpstan-type LeaveInterval array{start: int, end: int, paid: bool}
 * @phpstan-type Segment array{start: int, end: int, overtime: bool, night: bool, holiday_id: int|null}
 * @phpstan-type Summary array{credited_minutes: int, late_minutes: int, undertime_minutes: int, absent_minutes: int, unpaid_leave_minutes: int, segments: list<Segment>}
 */
final class DailyTimeSummary
{
    /**
     * Intervals are half-open and use Unix timestamps. The caller classifies the
     * scheduled obligation and supplies actual holiday and night boundaries.
     *
     * @param  list<Interval>  $punches
     * @param  Interval|null  $scheduled
     * @param  list<LeaveInterval>  $breaks
     * @param  list<LeaveInterval>  $leave
     * @param  list<array{start: int, end: int, id: int}>  $holidays
     * @param  list<Interval>  $night
     * @return Summary
     */
    public function calculate(array $punches, ?array $scheduled, array $breaks, array $leave, array $holidays, array $night): array
    {
        $events = [];
        foreach ($punches as $punch) {
            $this->add($events, $punch, 'work');
        }
        if ($scheduled !== null) {
            $this->add($events, $scheduled, 'scheduled');
        }
        foreach ($breaks as $break) {
            $this->add($events, $break, $break['paid'] ? 'paid_break' : 'unpaid_break');
        }
        foreach ($leave as $entry) {
            $this->add($events, $entry, $entry['paid'] ? 'paid_leave' : 'unpaid_leave');
        }
        foreach ($night as $window) {
            $this->add($events, $window, 'night');
        }
        foreach ($holidays as $holiday) {
            $this->add($events, $holiday, 'holiday_'.$holiday['id']);
        }
        ksort($events, SORT_NUMERIC);

        $active = [];
        $segments = [];
        $uncovered = [];
        $firstCovered = $lastCovered = null;
        $credited = $unpaid = 0;
        $points = array_keys($events);
        foreach ($points as $index => $start) {
            foreach ($events[$start] as $kind => $delta) {
                $active[$kind] = ($active[$kind] ?? 0) + $delta;
                if ($active[$kind] === 0) {
                    unset($active[$kind]);
                }
            }

            $end = $points[$index + 1] ?? $start;
            if ($end === $start || isset($active['unpaid_break'])) {
                continue;
            }

            $working = isset($active['work']);
            $expected = isset($active['scheduled']);
            if ($working && ! isset($active['paid_break'])) {
                $this->appendSegment($segments, $start, $end, ! $expected, $active);
            }
            if (! $expected) {
                continue;
            }
            if (! $working && ! isset($active['paid_leave']) && ! isset($active['unpaid_leave'])) {
                $uncovered[] = ['start' => $start, 'end' => $end];

                continue;
            }

            $firstCovered ??= $start;
            $lastCovered = $end;
            if ($working || isset($active['paid_leave'])) {
                $credited += $end - $start;
            } else {
                $unpaid += $end - $start;
            }
        }

        $late = $undertime = $absent = 0;
        foreach ($uncovered as ['start' => $start, 'end' => $end]) {
            $seconds = $end - $start;
            if ($firstCovered === null) {
                $absent += $seconds;
            } elseif ($end <= $firstCovered) {
                $late += $seconds;
            } elseif ($start >= $lastCovered) {
                $undertime += $seconds;
            } else {
                $absent += $seconds;
            }
        }

        return [
            'credited_minutes' => intdiv($credited, 60),
            'late_minutes' => intdiv($late, 60),
            'undertime_minutes' => intdiv($undertime, 60),
            'absent_minutes' => intdiv($absent, 60),
            'unpaid_leave_minutes' => intdiv($unpaid, 60),
            'segments' => $segments,
        ];
    }

    /**
     * @param  array<int, array<string, int>>  $events
     * @param  Interval  $interval
     */
    private function add(array &$events, array $interval, string $kind): void
    {
        ['start' => $start, 'end' => $end] = $interval;
        if ($start < $end) {
            $events[$start][$kind] = ($events[$start][$kind] ?? 0) + 1;
            $events[$end][$kind] = ($events[$end][$kind] ?? 0) - 1;
        }
    }

    /**
     * @param  list<Segment>  $segments
     * @param  array<string, int>  $active
     */
    private function appendSegment(array &$segments, int $start, int $end, bool $overtime, array $active): void
    {
        $holidayId = null;
        foreach (array_keys($active) as $kind) {
            if (str_starts_with($kind, 'holiday_')) {
                $id = (int) substr($kind, 8);
                $holidayId = $holidayId === null ? $id : min($holidayId, $id);
            }
        }

        $night = isset($active['night']);
        $index = array_key_last($segments);
        $previous = $index === null ? null : $segments[$index];
        if ($index !== null && $previous['end'] === $start && $previous['night'] === $night
            && $previous['overtime'] === $overtime && $previous['holiday_id'] === $holidayId) {
            $segments[$index]['end'] = $end;

            return;
        }

        $segments[] = ['start' => $start, 'end' => $end, 'overtime' => $overtime, 'night' => $night, 'holiday_id' => $holidayId];
    }
}
