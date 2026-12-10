<?php

namespace Tests\Unit;

use App\Support\LeavePolicy;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class LeavePolicyTest extends TestCase
{
    public function test_working_days_are_represented_as_exact_half_day_units(): void
    {
        $this->assertSame(3, LeavePolicy::units('1.5'));
        $this->assertSame(-1, LeavePolicy::units('-0.50'));
        $this->assertSame(20_000, LeavePolicy::units('10000'));
        $this->assertNull(LeavePolicy::units('0.25'));
        $this->assertNull(LeavePolicy::units('10000.5'));
    }

    public function test_cycles_include_only_month_boundaries_inside_the_policy_window(): void
    {
        $boundaries = LeavePolicy::cycles(new DateTimeImmutable('2026-12-15'), new DateTimeImmutable('2027-02-01'));
        $this->assertSame(['2027-01-01', '2027-02-01'], array_map(
            fn (DateTimeImmutable $day): string => $day->format('Y-m-d'),
            iterator_to_array($boundaries),
        ));
        $this->assertTrue(LeavePolicy::accruesOn('annually', new DateTimeImmutable('2027-01-01')));
        $this->assertFalse(LeavePolicy::accruesOn('annually', new DateTimeImmutable('2027-02-01')));
        $this->assertTrue(LeavePolicy::accruesOn('monthly', new DateTimeImmutable('2027-02-01')));
        $this->assertFalse(LeavePolicy::accruesOn('monthly', new DateTimeImmutable('2027-02-02')));
    }
}
