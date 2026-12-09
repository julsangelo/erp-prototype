<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentClassification;
use App\Models\JobPosition;
use App\Models\PayrollGroup;
use App\Models\Worksite;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Employee> */
class EmployeeFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'employee_number' => strtoupper(fake()->unique()->bothify('EMP-????####????')),
            'legal_name' => fake()->name(),
        ];
    }

    public function readyForActivation(): static
    {
        return $this->state([
            'department_id' => fn (array $attributes) => Department::factory()->state(['company_id' => $attributes['company_id']]),
            'job_position_id' => fn (array $attributes) => JobPosition::factory()->state([
                'company_id' => $attributes['company_id'],
                'department_id' => $attributes['department_id'],
            ]),
            'worksite_id' => fn (array $attributes) => Worksite::factory()->state(['company_id' => $attributes['company_id']]),
            'employment_classification_id' => fn (array $attributes) => EmploymentClassification::factory()->state(['company_id' => $attributes['company_id']]),
            'payroll_group_id' => fn (array $attributes) => PayrollGroup::factory()->state(['company_id' => $attributes['company_id']]),
            'hire_date' => '2026-01-02',
            'pay_basis' => 'monthly',
        ]);
    }

    public function active(): static
    {
        return $this->readyForActivation()->state(['status' => Employee::ACTIVE]);
    }
}
