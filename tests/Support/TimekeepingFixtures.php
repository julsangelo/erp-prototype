<?php

namespace Tests\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmploymentAssignment;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\AttendanceImports;
use App\Support\Timekeeping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class TimekeepingFixtures
{
    public const string Date = '2027-01-11';

    /** @return array{PayrollGroup, PayrollPeriod, Employee} */
    public static function cutoff(User $approver, ?User $employeeUser = null, bool $scheduled = true): array
    {
        $group = PayrollGroup::factory()->create();
        $period = PayrollPeriod::factory()->create([
            'payroll_group_id' => $group->id, 'cutoff_start' => self::Date, 'cutoff_end' => self::Date,
        ]);
        $manager = Employee::factory()->active()->create(['user_id' => $approver->id]);
        $employee = Employee::factory()->active()->create(['payroll_group_id' => $group->id, 'user_id' => $employeeUser?->id]);
        EmploymentAssignment::factory()->for($employee)->reportingTo($manager)->create([
            'effective_from' => '2026-01-02', 'payroll_group_id' => $group->id,
        ]);
        if ($scheduled) {
            EmployeeScheduleAssignment::factory()->for($employee)->for(WorkShift::factory())->create([
                'effective_from' => '2026-01-02',
            ]);
        }

        return [$group, $period, $employee];
    }

    public static function day(User $approver): int
    {
        [$group, $period] = self::cutoff($approver);
        app(Timekeeping::class)->prepare($group, $period, null, null);

        return (int) DB::table('timekeeping_days')->where('payroll_period_id', $period->id)->value('id');
    }

    public static function batch(Employee $employee, User $actor, string $arrival, string $departure): int
    {
        Storage::fake('local');
        $date = self::Date;
        $file = AttendanceFixtures::csv(["{$employee->employee_number},{$date},{$date} {$arrival},{$departure}"]);

        return app(AttendanceImports::class)->preview(Company::current(), $actor->id, $file, 'Asia/Manila');
    }
}
