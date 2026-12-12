<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\EmployeeScheduleAssignment;
use App\Models\HolidayCalendarEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\AttendanceImports;
use App\Support\Timekeeping;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AttendanceFixtures;
use Tests\Support\TimekeepingFixtures;
use Tests\TestCase;

class TimekeepingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_cutoff_rejects_unresolved_sources_and_stale_cutoff_revisions(): void
    {
        $this->withoutVite();
        $officer = User::factory()->admin()->create();
        $manager = User::factory()->withRole('department_head')->create();
        [$group, $period, $employee] = TimekeepingFixtures::cutoff($manager, scheduled: false);
        $batch = TimekeepingFixtures::batch($employee, $officer, '08:00', '');
        app(AttendanceImports::class)->confirm(Company::current(), $officer->id, $batch, false);
        LeaveRequest::factory()->for($employee)->for(LeaveType::factory()->unpaid())->create([
            'starts_on' => TimekeepingFixtures::Date, 'ends_on' => TimekeepingFixtures::Date,
            'working_days' => [TimekeepingFixtures::Date => 3], 'status' => LeaveRequest::Submitted,
        ]);
        $params = [$group, $period];
        $this->actingAs($officer)->post(route('hr.payroll-groups.periods.prepare', $params))->assertSessionHasNoErrors();
        $this->get(route('hr.payroll-groups.periods.cutoff', $params))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('hr/timekeeping/cutoff')->where('checklist.ready', false)
            ->where('checklist.days.0.blockers.0', 'Missing effective schedule')
            ->where('checklist.days.0.blockers.1', 'Unresolved attendance exceptions')
            ->where('checklist.days.0.blockers.2', 'Pending leave'));
        $this->post(route('hr.payroll-groups.periods.lock', $params), [
            'revision' => str_repeat('0', 64),
        ])->assertSessionHasErrors(['revision' => 'Cutoff inputs changed. Review the current checklist before locking.']);
        $checklist = app(Timekeeping::class)->checklist($group, $period->refresh());
        $this->post(route('hr.payroll-groups.periods.lock', $params), [
            'revision' => $checklist['revision'],
        ])->assertSessionHasErrors(['revision' => 'Resolve all cutoff blockers before locking.']);
        $this->assertNull($period->refresh()->locked_at);
    }

    public function test_assigned_manager_reviews_time_and_overtime_before_an_immutable_cutoff_lock(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2027, 1, 12));
        $officer = User::factory()->admin()->create();
        $manager = User::factory()->withRole('department_head')->create();
        $other = User::factory()->withRole('department_head')->create();
        [$group, $period, $employee] = TimekeepingFixtures::cutoff($manager, $other);
        $batch = TimekeepingFixtures::batch($employee, $officer, '08:00', '2027-01-11 18:00');
        app(AttendanceImports::class)->confirm(Company::current(), $officer->id, $batch, false);
        $leave = LeaveRequest::factory()->for($employee)->for(LeaveType::factory()->unpaid())->create([
            'starts_on' => TimekeepingFixtures::Date, 'ends_on' => TimekeepingFixtures::Date,
            'working_days' => [TimekeepingFixtures::Date => 2], 'status' => LeaveRequest::Approved,
        ]);
        $params = [$group, $period];
        $this->actingAs($officer)->post(route('hr.payroll-groups.periods.prepare', $params))->assertSessionHasNoErrors();
        $day = (int) DB::table('timekeeping_days')->where('payroll_period_id', $period->id)->value('id');
        $decide = route('hr.timekeeping.decide', $day);
        $payload = ['revision' => 1, 'decision' => 'approve_time'];
        $this->actingAs($other)->get(route('hr.timekeeping.index'))->assertInertia(fn (AssertableInertia $page) => $page->has('days.data', 0));
        $this->post($decide, $payload)->assertNotFound();
        $this->actingAs($officer)->post($decide, $payload)->assertForbidden();
        $this->actingAs($manager)->post($decide, [...$payload, 'revision' => 2])->assertSessionHasErrors('revision');
        $this->post($decide, $payload)->assertSessionHasNoErrors();
        $this->post($decide, $payload)->assertSessionHasNoErrors();

        $review = app(Timekeeping::class);
        $before = $review->checklist($group, $period->refresh());
        $this->assertFalse($before['ready']);
        $this->assertSame([], $before['days'][0]['approval']['approved_segments']);
        $this->post($decide, ['revision' => 1, 'decision' => 'approved', 'reason' => 'Approved month-end work'])->assertSessionHasNoErrors();
        $after = $review->checklist($group, $period->refresh());
        $this->assertTrue($after['ready']);
        $this->assertCount(1, $after['days'][0]['approval']['approved_segments']);
        $this->assertSame(540, $after['days'][0]['input']['summary']['credited_minutes']);

        $lock = route('hr.payroll-groups.periods.lock', $params);
        $this->actingAs($officer)->post($lock, ['revision' => $before['revision']])->assertSessionHasErrors('revision');
        $this->post($lock, ['revision' => $after['revision']])->assertSessionHasNoErrors();
        $snapshot = $period->refresh()->getAttribute('timekeeping_snapshot');
        $this->post($lock, ['revision' => $after['revision']])->assertSessionHasNoErrors();

        $this->post(route('hr.leave-requests.reverse', $leave), [
            'revision' => $leave->revision, 'reason' => 'Attempted change after cutoff',
        ])->assertSessionHasErrors('payroll');
        $this->assertSame(LeaveRequest::Approved, $leave->refresh()->status);

        $lateBatch = TimekeepingFixtures::batch($employee, $officer, '09:00', '2027-01-11 17:00');
        $this->post(route('hr.attendance.confirm', $lateBatch))->assertSessionHasErrors('batch');
        $this->assertDatabaseMissing('attendance_punches', ['attendance_import_id' => $lateBatch]);

        $punch = DB::table('attendance_punches')->where('attendance_import_id', $batch)->value('id');
        $this->post(route('hr.attendance.correct', $punch), [
            'clock_in' => '2027-01-11 08:30', 'clock_out' => '2027-01-11 18:00', 'reason' => 'Verified later correction',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('attendance_corrections', ['attendance_punch_id' => $punch, 'adjustment_period_id' => $period->id]);
        $this->assertSame($snapshot, $period->refresh()->getAttribute('timekeeping_snapshot'));
    }

    public function test_approved_correction_resolves_a_missing_punch_and_retains_the_reason(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 12));
        $officer = User::factory()->admin()->create();
        $manager = User::factory()->withRole('department_head')->create();
        [$group, $period, $employee] = TimekeepingFixtures::cutoff($manager);
        $batch = TimekeepingFixtures::batch($employee, $officer, '08:00', '');
        app(AttendanceImports::class)->confirm(Company::current(), $officer->id, $batch, false);
        $punch = (int) DB::table('attendance_punches')->where('attendance_import_id', $batch)->value('id');
        $review = app(Timekeeping::class);
        $review->prepare($group, $period, null, null);
        $day = (int) DB::table('timekeeping_days')->where('payroll_period_id', $period->id)->value('id');
        $this->actingAs($officer)->post(route('hr.attendance.correct', $punch), [
            'clock_in' => '2027-01-11 08:00', 'clock_out' => '2027-01-11 17:00', 'reason' => 'Verified sign-out sheet',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, $review->checklist($group, $period)['days'][0]['input']['summary']['credited_minutes']);

        $review->prepare($group, $period, null, null);
        $this->actingAs($manager)->post(route('hr.timekeeping.decide', $day), [
            'revision' => 2, 'punch' => $punch, 'decision' => 'approved', 'reason' => 'Signed copy matches the attendance register',
        ])->assertSessionHasNoErrors();

        $resolved = $review->checklist($group, $period)['days'][0];
        $this->assertSame([], $resolved['input']['exceptions']);
        $this->assertSame(540, $resolved['input']['summary']['credited_minutes']);
        $this->assertSame(3, $resolved['approval']['revision']);
        $this->assertDatabaseHas('attendance_corrections', [
            'attendance_punch_id' => $punch, 'decision' => 'approved', 'decided_by' => $manager->id,
            'reason' => 'Verified sign-out sheet', 'decision_reason' => 'Signed copy matches the attendance register',
        ]);
        $this->assertNull(DB::table('attendance_punches')->where('id', $punch)->value('clock_out_at'));
    }

    public function test_overnight_punch_uses_the_configured_end_date_and_actual_holiday_boundary(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 12));
        Storage::fake('local');
        $officer = User::factory()->admin()->create();
        $manager = User::factory()->withRole('department_head')->create();
        [$group, $period, $employee] = TimekeepingFixtures::cutoff($manager, scheduled: false);
        EmployeeScheduleAssignment::factory()->for($employee)->for(WorkShift::factory()->overnight()->state([
            'work_date_attribution' => 'end',
        ]))->create(['effective_from' => '2026-01-02']);
        $holiday = HolidayCalendarEntry::factory()->create(['date' => '2027-01-10']);
        $file = AttendanceFixtures::csv(["{$employee->employee_number},2027-01-10,2027-01-10 22:00,2027-01-11 06:00"]);
        $imports = app(AttendanceImports::class);
        $company = Company::current();
        $batch = $imports->preview($company, $officer->id, $file, 'Asia/Manila');
        $imports->confirm($company, $officer->id, $batch, false);

        $review = app(Timekeeping::class);
        $review->prepare($group, $period, '22:00', '05:00');
        $day = $review->checklist($group, $period->refresh())['days'][0];

        $this->assertSame('2027-01-11', $day['work_date']);
        $this->assertSame(480, $day['input']['summary']['credited_minutes']);
        $this->assertSame([$holiday->id, null, null], array_column($day['input']['summary']['segments'], 'holiday_id'));
        $this->assertSame([true, true, false], array_column($day['input']['summary']['segments'], 'night'));
        $this->assertSame([false, false, false], array_column($day['input']['summary']['segments'], 'overtime'));
        $review->decide($manager, $day['approval']['id'], 1, 'approve_time', null, null);
        $approved = $review->checklist($group, $period)['days'][0]['approval'];
        $this->assertCount(2, $approved['approved_segments']);
    }
}
