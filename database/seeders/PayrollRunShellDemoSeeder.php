<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\PayrollComponent;
use App\Models\PayrollGroup;
use App\Models\PayrollRun;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PayrollRunShellDemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(PayrollCalendarDemoSeeder::class);
        $company = Company::current();

        DB::transaction(function () use ($company): void {
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $group = PayrollGroup::query()->where('company_id', $company->id)
                ->where('code', 'DEMO-SEMI-MONTHLY')->lockForUpdate()->firstOrFail();
            $period = $group->periods()->orderBy('cutoff_start')->firstOrFail();

            if (! PayrollComponent::query()->where('company_id', $company->id)->where('code', 'DEMO-BASIC')->exists()) {
                $component = new PayrollComponent;
                $component->forceFill([
                    'company_id' => $company->id, 'code' => 'DEMO-BASIC', 'label' => 'Demo basic pay',
                    'category' => 'basic_pay', 'classification' => PayrollComponent::classificationFor('basic_pay'),
                    'calculation_mode' => 'amount', 'tax_treatment' => 'unknown', 'contribution_treatment' => 'unknown',
                    'effective_from' => $period->cutoff_start, 'is_active' => false,
                ])->save();
            }

            if (! PayrollRun::query()->where('company_id', $company->id)
                ->where('payroll_period_id', $period->id)->where('run_type', PayrollRun::Regular)->exists()) {
                $run = new PayrollRun;
                $run->forceFill([
                    'company_id' => $company->id, 'payroll_group_id' => $group->id,
                    'payroll_period_id' => $period->id, 'run_type' => PayrollRun::Regular, 'pay_date' => $period->pay_date,
                ])->save();
            }
        }, attempts: 3);
    }
}
