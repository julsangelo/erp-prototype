<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\WorkShift;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeScheduleAssignment> */
class EmployeeScheduleAssignmentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'work_shift_id' => WorkShift::factory(),
            'effective_from' => '2027-01-01',
            'effective_until' => null,
        ];
    }
}
