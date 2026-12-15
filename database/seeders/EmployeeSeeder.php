<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Employee;
use Illuminate\Database\Seeder;

class EmployeeSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::current();

        if (! Employee::query()->forCompany($company)->where('employee_number', 'EMP-DEMO00000001')->exists()) {
            Employee::factory()->create([
                'company_id' => $company->id,
                'employee_number' => 'EMP-DEMO00000001',
                'legal_name' => 'Alex Rivera',
                'work_email' => 'alex.rivera@example.test',
            ]);
        }
    }
}
