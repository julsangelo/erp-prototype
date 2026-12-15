<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmploymentAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmploymentAssignment> */
class EmploymentAssignmentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'effective_from' => '2027-01-01',
        ];
    }

    public function reportingTo(Employee $manager): static
    {
        return $this->state(['manager_id' => $manager->id]);
    }
}
