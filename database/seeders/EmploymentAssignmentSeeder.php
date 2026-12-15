<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use Illuminate\Database\Seeder;

class EmploymentAssignmentSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(EmployeeSeeder::class);
        $employee = Employee::query()->forCompany(Company::current())
            ->where('employee_number', 'EMP-DEMO00000001')->firstOrFail();

        $employee->employmentAssignments()->firstOrCreate(
            ['effective_from' => '2027-01-01'],
            $employee->only(EmploymentAssignment::ORGANIZATION_FIELDS),
        );
    }
}
