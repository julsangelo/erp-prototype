<?php

namespace Tests\Unit;

use App\Support\ShiftPattern;
use DateTimeInterface;
use PHPUnit\Framework\TestCase;

class ShiftPatternTest extends TestCase
{
    public function test_day_shift_resolves_paid_and_unpaid_breaks(): void
    {
        $pattern = new ShiftPattern('Asia/Manila', '08:00', '17:00', false, 'start', [1, 2, 3, 4, 5], [
            ['offset' => 425, 'minutes' => 10, 'paid' => true],
            ['offset' => 240, 'minutes' => 60, 'paid' => false],
        ]);

        $interval = $pattern->interval(ShiftPattern::workDate('2027-01-04'));

        $this->assertNotNull($interval);
        $this->assertSame('2027-01-04T08:00:00+08:00', $interval['start']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-01-04T17:00:00+08:00', $interval['end']->format(DateTimeInterface::ATOM));
        $this->assertSame([
            ['2027-01-04T12:00:00+08:00', '2027-01-04T13:00:00+08:00', false],
            ['2027-01-04T15:05:00+08:00', '2027-01-04T15:15:00+08:00', true],
        ], array_map(fn (array $break): array => [
            $break['start']->format(DateTimeInterface::ATOM), $break['end']->format(DateTimeInterface::ATOM), $break['paid'],
        ], $interval['breaks']));
    }

    public function test_overnight_shift_uses_end_date_to_choose_weekday_and_places_break_after_midnight(): void
    {
        $pattern = new ShiftPattern('Asia/Manila', '22:00', '06:00', true, 'end', [1], [
            ['offset' => 180, 'minutes' => 30, 'paid' => false],
        ]);

        $interval = $pattern->interval(ShiftPattern::workDate('2027-01-04'));

        $this->assertNotNull($interval);
        $this->assertSame('2027-01-03T22:00:00+08:00', $interval['start']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-01-04T06:00:00+08:00', $interval['end']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-01-04T01:00:00+08:00', $interval['breaks'][0]['start']->format(DateTimeInterface::ATOM));
        $this->assertNull($pattern->interval(ShiftPattern::workDate('2027-01-03')));
    }

    public function test_shift_resolves_with_the_offset_on_each_boundary_of_a_clock_change(): void
    {
        $pattern = new ShiftPattern('America/New_York', '01:30', '04:00', false, 'start', [7], [
            ['offset' => 45, 'minutes' => 60, 'paid' => false],
        ]);

        $spring = $pattern->interval(ShiftPattern::workDate('2027-03-14'));
        $fall = $pattern->interval(ShiftPattern::workDate('2027-11-07'));

        $this->assertNotNull($spring);
        $this->assertSame('2027-03-14T01:30:00-05:00', $spring['start']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-03-14T04:00:00-04:00', $spring['end']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-03-14T03:00:00-04:00', $spring['breaks'][0]['start']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-03-14T03:15:00-04:00', $spring['breaks'][0]['end']->format(DateTimeInterface::ATOM));
        $this->assertNotNull($fall);
        $this->assertSame('2027-11-07T01:30:00-04:00', $fall['start']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-11-07T04:00:00-05:00', $fall['end']->format(DateTimeInterface::ATOM));
    }
}
