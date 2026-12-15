<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Employee;
use Illuminate\Database\Seeder;

class EmployeeCompensationSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(EmployeeSeeder::class);
        $employee = Employee::query()->forCompany(Company::current())
            ->where('employee_number', 'EMP-DEMO00000001')->firstOrFail();

        $employee->compensations()->firstOrCreate(
            ['effective_from' => '2027-01-01'],
            ['pay_basis' => 'monthly', 'basic_rate_units' => 320000000, 'change_reason' => 'Demo basic rate'],
        );
    }
}
