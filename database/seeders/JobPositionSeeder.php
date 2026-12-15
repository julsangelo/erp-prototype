<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Department;
use App\Models\JobPosition;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Database\Seeder;

class JobPositionSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::current();
        $department = Department::query()->where('company_id', $company->id)
            ->where('status', RecordStatus::Active)->where('code', 'OPS')->first();

        if ($department !== null) {
            $position = JobPosition::query()->where('company_id', $company->id)->firstOrNew(
                ['code' => 'OPS-COORD'],
                ['department_id' => $department->id, 'title' => 'Operations Coordinator'],
            );

            if (! $position->exists) {
                $position->company_id = $company->id;
                $position->save();
            }
        }
    }
}
