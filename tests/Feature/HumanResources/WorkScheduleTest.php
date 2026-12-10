<?php

namespace Tests\Feature\HumanResources;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmploymentAssignment;
use App\Models\HolidayCalendarEntry;
use App\Models\User;
use App\Models\WorkShift;
use App\Models\Worksite;
use App\Support\ScheduleResolver;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WorkScheduleTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', 'Asia/Manila'));
    }

    public function test_shift_creation_stores_the_explicit_pattern_and_default_timezone(): void
    {
        $actor = User::factory()->withRole('hr_officer')->create();
        $this->actingAs($actor);
        $response = $this->post(route('hr.work-schedules.store'), $this->shiftPayload([
            'code' => '  overnight  ',
            'starts_at' => '22:00',
            'ends_at' => '06:00',
            'ends_next_day' => '1',
            'work_date_attribution' => 'end',
            'holiday_rest_day' => 'rest_day',
            'breaks' => [
                ['offset' => '220', 'minutes' => '25', 'paid' => '0'],
                ['offset' => '100', 'minutes' => '10', 'paid' => '1'],
            ],
        ]));

        $shift = WorkShift::query()->where('code', 'OVERNIGHT')->firstOrFail();
        $response->assertRedirectToRoute('hr.work-schedules.show', $shift)->assertSessionHasNoErrors();
        $this->assertSame('Asia/Manila', $shift->timezone);
        $this->assertTrue($shift->ends_next_day);
        $this->assertSame('end', $shift->work_date_attribution);
        $this->assertSame('rest_day', $shift->holiday_rest_day);
        $breaks = array_map(function (array $break): array {
            ksort($break);

            return $break;
        }, $shift->breaks);
        $this->assertSame([
            ['minutes' => 10, 'offset' => 100, 'paid' => true],
            ['minutes' => 25, 'offset' => 220, 'paid' => false],
        ], $breaks);
        $this->assertDatabaseHas(ActivityLog::class, [
            'event' => 'hr.schedule.shift.created',
            'company_id' => $shift->company_id,
            'user_id' => $actor->id,
            'subject_type' => null,
            'subject_id' => null,
            'properties' => null,
        ]);

        $this->get(route('hr.work-schedules.show', $shift))->assertInertia(
            fn (AssertableInertia $page) => $page->component('hr/work-schedules')
                ->where('shift.id', $shift->id)
                ->where('shiftInUse', false)
                ->where('shift.breaks.1.offset', 220),
        );
    }

    #[DataProvider('invalidPatterns')]
    public function test_invalid_shift_patterns_are_rejected(array $overrides, string $error): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());

        $this->post(route('hr.work-schedules.store'), $this->shiftPayload($overrides))
            ->assertSessionHasErrors(['pattern' => $error]);

        $this->assertDatabaseCount('work_shifts', 0);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidPatterns(): array
    {
        $duration = 'A shift must last less than 24 hours and explicitly indicate an end after midnight.';
        $breaks = 'Breaks must fit within the shift and cannot overlap.';

        return [
            'ambiguous overnight' => [['starts_at' => '22:00', 'ends_at' => '06:00'], $duration],
            'zero duration' => [['ends_at' => '08:00'], $duration],
            'longer than a day' => [['ends_next_day' => true], $duration],
            'outside shift' => [['breaks' => [['offset' => 530, 'minutes' => 20, 'paid' => false]]], $breaks],
            'overlapping breaks' => [['breaks' => [
                ['offset' => 100, 'minutes' => 45, 'paid' => true],
                ['offset' => 120, 'minutes' => 30, 'paid' => false],
            ]], $breaks],
        ];
    }

    public function test_assignment_dates_and_planned_intervals_cannot_overlap(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $employee = Employee::factory()->create();
        $night = WorkShift::factory()->overnight()->create();
        $endAttributed = WorkShift::factory()->overnight()->create(['work_date_attribution' => 'end']);
        $day = WorkShift::factory()->create();
        $url = route('hr.employees.schedule.store', $employee);

        $this->post($url, ['work_shift_id' => $night->id, 'effective_from' => '2027-01-04'])
            ->assertRedirectToRoute('hr.employees.schedule.show', $employee)->assertSessionHasNoErrors();
        $nightAssignment = EmployeeScheduleAssignment::query()->firstOrFail();
        $this->post($url, ['work_shift_id' => $day->id, 'effective_from' => '2027-01-05'])
            ->assertSessionHasErrors(['effective_from' => 'This schedule overlaps an existing assignment.']);

        $this->patch(route('hr.employees.schedule.update', [$employee, $nightAssignment]), ['effective_until' => '2027-01-05'])
            ->assertRedirectToRoute('hr.employees.schedule.show', $employee)->assertSessionHasNoErrors();
        $this->post($url, ['work_shift_id' => $endAttributed->id, 'effective_from' => '2027-01-05'])
            ->assertSessionHasErrors(['effective_from' => 'Planned shift times overlap at the assignment boundary.']);
        $this->post($url, ['work_shift_id' => $day->id, 'effective_from' => '2027-01-05'])
            ->assertRedirectToRoute('hr.employees.schedule.show', $employee)->assertSessionHasNoErrors();

        $resolver = app(ScheduleResolver::class);
        $this->assertNull($resolver->forWorkDate($employee, '2027-01-03'));
        $overnight = $resolver->atInstant($employee, CarbonImmutable::parse('2027-01-04T20:00:00Z'));
        $this->assertNotNull($overnight);
        $this->assertNotNull($overnight['interval']);
        $this->assertSame('2027-01-04', $overnight['work_date']);
        $this->assertSame('2027-01-04T22:00:00+08:00', $overnight['interval']['start']->format(DateTimeInterface::ATOM));
        $this->assertSame('2027-01-05T06:00:00+08:00', $overnight['interval']['end']->format(DateTimeInterface::ATOM));

        $next = $resolver->atInstant($employee, CarbonImmutable::parse('2027-01-04T22:00:00Z'));
        $this->assertSame($day->id, $next['assignment']->work_shift_id ?? null);
        $this->assertSame('2027-01-05', $next['work_date'] ?? null);
        $this->assertDatabaseCount('employee_schedule_assignments', 2);
    }

    public function test_deactivation_preserves_history_and_inactive_shifts_cannot_be_assigned(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $employee = Employee::factory()->create();
        $shift = WorkShift::factory()->create();
        $assignment = EmployeeScheduleAssignment::factory()->for($employee)->for($shift)->create();

        $this->patch(route('hr.work-schedules.update', $shift), $this->shiftPayload(['code' => $shift->code]))
            ->assertSessionHasErrors(['pattern' => 'This shift has assignment history. Create a new shift for changes.']);
        $this->patch(route('hr.work-schedules.status', $shift), ['is_active' => false])
            ->assertRedirectToRoute('hr.work-schedules.show', $shift);

        $historical = app(ScheduleResolver::class)->forWorkDate($employee, '2027-01-04');
        $this->assertSame($assignment->id, $historical['assignment']->id ?? null);
        $this->assertFalse($shift->refresh()->is_active);
        $other = Employee::factory()->create();
        $this->post(route('hr.employees.schedule.store', $other), ['work_shift_id' => $shift->id, 'effective_from' => '2027-01-05'])
            ->assertSessionHasErrors(['work_shift_id' => 'Select an active work shift.']);
        $this->assertDatabaseCount('employee_schedule_assignments', 1);

        $this->get(route('hr.employees.schedule.show', $employee))->assertInertia(
            fn (AssertableInertia $page) => $page->component('hr/employee-schedule')
                ->where('assignments.data.0.shift.is_active', false)->has('shifts', 0),
        );
    }

    public function test_overnight_assignments_can_conflict_across_the_date_line_even_with_a_gap_between_work_dates(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $employee = Employee::factory()->create();
        $west = WorkShift::factory()->overnight()->create([
            'timezone' => 'Pacific/Pago_Pago', 'starts_at' => '23:59', 'ends_at' => '23:58',
        ]);
        $east = WorkShift::factory()->overnight()->create([
            'timezone' => 'Pacific/Kiritimati', 'starts_at' => '00:01', 'ends_at' => '00:00',
            'work_date_attribution' => 'end',
        ]);
        EmployeeScheduleAssignment::factory()->for($employee)->for($west)->create([
            'effective_from' => '2027-01-04', 'effective_until' => '2027-01-05',
        ]);

        $this->post(route('hr.employees.schedule.store', $employee), [
            'work_shift_id' => $east->id, 'effective_from' => '2027-01-08',
        ])->assertSessionHasErrors(['effective_from' => 'Planned shift times overlap at the assignment boundary.']);

        $this->assertDatabaseCount('employee_schedule_assignments', 1);
    }

    public function test_instant_outside_planned_time_uses_the_shift_local_date(): void
    {
        $employee = Employee::factory()->create();
        $shift = WorkShift::factory()->create(['timezone' => 'America/Los_Angeles']);
        EmployeeScheduleAssignment::factory()->for($employee)->for($shift)->create();

        $resolved = app(ScheduleResolver::class)->atInstant($employee, CarbonImmutable::parse('2027-01-04T02:00:00Z'));

        $this->assertSame('2027-01-03', $resolved['work_date'] ?? null);
        $this->assertSame('rest_day', $resolved['day_type'] ?? null);
    }

    #[DataProvider('restDayPolicies')]
    public function test_holiday_on_a_rest_day_uses_recorded_policy(string $policy, string $type): void
    {
        $employee = Employee::factory()->create();
        $shift = WorkShift::factory()->create(['holiday_rest_day' => $policy]);
        EmployeeScheduleAssignment::factory()->for($employee)->for($shift)->create();
        $holiday = HolidayCalendarEntry::factory()->create(['date' => '2027-01-09']);

        $resolved = app(ScheduleResolver::class)->forWorkDate($employee, '2027-01-09');

        $this->assertNotNull($resolved);
        $this->assertSame($type, $resolved['day_type']);
        $this->assertTrue($resolved['is_rest_day']);
        $this->assertSame($holiday->id, $resolved['holiday']?->id);
        $this->assertNull($resolved['interval']);
    }

    /** @return array<string, array{string, string}> */
    public static function restDayPolicies(): array
    {
        return [
            'holiday takes precedence' => ['holiday', 'holiday'],
            'rest day takes precedence' => ['rest_day', 'rest_day'],
        ];
    }

    public function test_holiday_lookup_uses_the_historical_worksite_and_falls_back_to_the_company_calendar(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $local = Worksite::factory()->inactive()->create();
        $current = Worksite::factory()->create();
        $employee = Employee::factory()->create(['worksite_id' => $current->id]);
        EmploymentAssignment::factory()->for($employee)->create(['worksite_id' => $local->id, 'effective_from' => '2027-01-01']);
        EmploymentAssignment::factory()->for($employee)->create(['worksite_id' => $current->id, 'effective_from' => '2027-01-05']);
        $shift = WorkShift::factory()->create(['working_days' => [2, 3, 4, 5]]);
        EmployeeScheduleAssignment::factory()->for($employee)->for($shift)->create();
        $companyHoliday = HolidayCalendarEntry::factory()->create(['date' => '2027-01-04']);
        $this->post(route('hr.holiday-calendars.store'), [
            'date' => '2027-01-04', 'label' => 'Local closure', 'classification' => 'Local holiday',
            'source' => 'Test notice', 'reference' => 'Notice 1', 'worksite_id' => $local->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $siteHoliday = HolidayCalendarEntry::query()->where('worksite_id', $local->id)->firstOrFail();
        $resolver = app(ScheduleResolver::class);

        $this->get(route('hr.holiday-calendars.show', $siteHoliday))->assertInertia(
            fn (AssertableInertia $page) => $page->component('hr/holiday-calendars')
                ->where('entry.date', '2027-01-04')->where('entry.worksite.name', $local->name)
                ->where('entry.reference', 'Notice 1'),
        );
        $resolved = $resolver->forWorkDate($employee, '2027-01-04');
        $this->assertNotNull($resolved);
        $this->assertSame($siteHoliday->id, $resolved['holiday']?->id);
        $this->assertTrue($resolved['is_rest_day']);
        $this->assertSame('holiday_and_rest_day', $resolved['day_type']);
        $this->assertNull($resolved['interval']);

        $siteHoliday->is_active = false;
        $siteHoliday->save();
        $this->assertSame($companyHoliday->id, $resolver->holidayForWorkDate($employee, '2027-01-04')?->id);
        $this->assertNull($resolver->holidayForWorkDate($employee, '2027-01-05'));
    }

    public function test_calendar_rejects_duplicate_scope_dates_and_foreign_identifiers_are_not_found(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $employee = Employee::factory()->create();
        $existing = HolidayCalendarEntry::factory()->create();
        $foreign = Company::create(['name' => 'Other company']);
        $foreignSite = Worksite::factory()->create(['company_id' => $foreign->id]);
        $foreignShift = WorkShift::factory()->create(['company_id' => $foreign->id]);
        $foreignEmployee = Employee::factory()->create(['company_id' => $foreign->id]);
        $payload = ['date' => $existing->date->toDateString(), 'label' => 'Duplicate', 'classification' => 'Company closure', 'source' => 'Test source'];

        $this->post(route('hr.holiday-calendars.store'), $payload)
            ->assertSessionHasErrors(['date' => 'This calendar already has an entry for that date.']);
        $this->post(route('hr.holiday-calendars.store'), [...$payload, 'worksite_id' => $foreignSite->id])->assertNotFound();
        $this->get(route('hr.work-schedules.show', $foreignShift))->assertNotFound();
        $this->get(route('hr.employees.schedule.show', $foreignEmployee))->assertNotFound();
        $this->post(route('hr.employees.schedule.store', $employee), ['work_shift_id' => $foreignShift->id, 'effective_from' => '2027-01-04'])
            ->assertNotFound();

        $this->assertDatabaseCount('holiday_calendar_entries', 1);
        $this->assertDatabaseCount('employee_schedule_assignments', 0);
    }

    public function test_payroll_officer_can_view_schedules_without_manage_options(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $employee = Employee::factory()->create();
        $shift = WorkShift::factory()->create();

        $this->get(route('hr.employees.schedule.show', $employee))->assertInertia(
            fn (AssertableInertia $page) => $page->component('hr/employee-schedule')
                ->where('record.id', $employee->id)->missing('record.work_email')->has('shifts', 0),
        );
        $this->patch(route('hr.work-schedules.status', $shift), ['is_active' => false])->assertForbidden();
        $this->assertTrue($shift->refresh()->is_active);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function shiftPayload(array $overrides = []): array
    {
        return [
            'code' => 'DAY', 'name' => 'Test shift', 'starts_at' => '08:00', 'ends_at' => '17:00',
            'ends_next_day' => false, 'work_date_attribution' => 'start', 'holiday_rest_day' => 'both',
            'working_days' => [1, 2, 3, 4, 5], 'breaks' => [], ...$overrides,
        ];
    }
}
