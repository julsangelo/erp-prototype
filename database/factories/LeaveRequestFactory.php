<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LeaveRequest> */
class LeaveRequestFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'employee_id' => fn (array $attributes) => Employee::factory()->state(['company_id' => $attributes['company_id']]),
            'leave_type_id' => fn (array $attributes) => LeaveType::factory()->state(['company_id' => $attributes['company_id']]),
            'requested_by' => User::factory(),
            'starts_on' => '2027-01-11',
            'ends_on' => '2027-01-11',
        ];
    }
}
