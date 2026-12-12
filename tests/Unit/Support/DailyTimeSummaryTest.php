<?php

namespace Tests\Unit\Support;

use App\Support\DailyTimeSummary;
use PHPUnit\Framework\TestCase;

class DailyTimeSummaryTest extends TestCase
{
    public function test_overlapping_punches_breaks_and_leave_are_counted_once(): void
    {
        $summary = (new DailyTimeSummary)->calculate(
            [$this->range(30, 300), $this->range(180, 360), $this->range(30, 300)],
            $this->range(0, 480),
            [[...$this->range(180, 240), 'paid' => false]],
            [[...$this->range(0, 120), 'paid' => true], [...$this->range(300, 420), 'paid' => false]],
            [],
            [],
        );

        $this->assertSame(300, $summary['credited_minutes']);
        $this->assertSame(60, $summary['unpaid_leave_minutes']);
        $this->assertSame(60, $summary['undertime_minutes']);
        $this->assertSame(0, $summary['late_minutes']);
        $this->assertSame(0, $summary['absent_minutes']);
    }

    public function test_uncovered_time_is_classified_by_its_position_in_the_shift(): void
    {
        $calculator = new DailyTimeSummary;
        $planned = $this->range(0, 480);
        $summary = $calculator->calculate([$this->range(15, 180), $this->range(195, 450)], $planned, [], [], [], []);

        $this->assertSame(15, $summary['late_minutes']);
        $this->assertSame(30, $summary['undertime_minutes']);
        $this->assertSame(15, $summary['absent_minutes']);
        $this->assertSame(480, $calculator->calculate([], $planned, [], [], [], [])['absent_minutes']);
    }

    public function test_overnight_segments_preserve_holiday_night_and_overtime_boundaries(): void
    {
        $summary = (new DailyTimeSummary)->calculate(
            [$this->range(0, 480)],
            $this->range(0, 420),
            [],
            [],
            [[...$this->range(120, 600), 'id' => 27]],
            [$this->range(-30, 450)],
        );

        $this->assertSame(420, $summary['credited_minutes']);
        $this->assertSame([
            [...$this->range(0, 120), 'overtime' => false, 'night' => true, 'holiday_id' => null],
            [...$this->range(120, 420), 'overtime' => false, 'night' => true, 'holiday_id' => 27],
            [...$this->range(420, 450), 'overtime' => true, 'night' => true, 'holiday_id' => 27],
            [...$this->range(450, 480), 'overtime' => true, 'night' => false, 'holiday_id' => 27],
        ], $summary['segments']);
    }

    /** @return array{start: int, end: int} */
    private function range(int $start, int $end): array
    {
        return ['start' => $start * 60, 'end' => $end * 60];
    }
}
