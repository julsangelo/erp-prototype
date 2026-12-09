<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\PayrollGroup;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PayrollCalendarDemoSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::current();

        DB::transaction(function () use ($company): void {
            Company::query()->lockForUpdate()->findOrFail($company->id);
            $group = PayrollGroup::query()->where('company_id', $company->id)->firstOrNew(
                ['code' => 'DEMO-SEMI-MONTHLY'],
                ['name' => 'Demo semi-monthly', 'currency' => 'PHP', 'timezone' => 'Asia/Manila', 'pay_basis' => 'monthly', 'frequency' => 'semi_monthly'],
            );

            if ($group->exists) {
                return;
            }

            $group->company_id = $company->id;
            $group->save();
            $group->periods()->createMany([
                ['cutoff_start' => '2027-01-01', 'cutoff_end' => '2027-01-15', 'pay_date' => '2027-01-20'],
                ['cutoff_start' => '2027-01-16', 'cutoff_end' => '2027-01-31', 'pay_date' => '2027-02-05'],
            ]);
        }, attempts: 3);
    }
}
