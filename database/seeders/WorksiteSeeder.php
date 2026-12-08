<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Worksite;
use Illuminate\Database\Seeder;

class WorksiteSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::current();

        if (filled($company->address)) {
            Worksite::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => 'MAIN'],
                ['name' => 'Main office', 'address' => $company->address, 'timezone' => 'Asia/Manila'],
            );
        }
    }
}
