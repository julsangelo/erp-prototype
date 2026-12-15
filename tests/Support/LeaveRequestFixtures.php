<?php

namespace Tests\Support;

use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmploymentAssignment;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;

final class LeaveRequestFixtures
{
    public static function draft(User $requester, User $approver, ?LeaveType $type = null, ?Employee $employee = null): LeaveRequest
    {
        if ($employee === null) {
            $manager = Employee::factory()->active()->create(['user_id' => $approver->id]);
            $employee = Employee::factory()->active()->create();
            EmploymentAssignment::factory()->for($employee)->reportingTo($manager)->create([
                'effective_from' => '2026-01-02',
                'payroll_group_id' => $employee->payroll_group_id,
            ]);
            EmployeeScheduleAssignment::factory()->for($employee)->create(['effective_from' => '2026-01-02']);
        }

        return LeaveRequest::factory()->for($employee)->for($type ?? LeaveType::factory()->unpaid()->create())->create([
            'requested_by' => $requester->id,
        ]);
    }
}
