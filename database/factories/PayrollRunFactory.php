<?php

namespace Database\Factories;

use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollRun> */
class PayrollRunFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'payroll_period_id' => PayrollPeriod::factory(),
            'payroll_group_id' => fn (array $attributes): int => PayrollPeriod::query()->findOrFail((int) $attributes['payroll_period_id'])->payroll_group_id,
            'company_id' => fn (array $attributes): int => PayrollGroup::query()->findOrFail((int) $attributes['payroll_group_id'])->company_id,
            'pay_date' => fn (array $attributes): string => PayrollPeriod::query()->findOrFail((int) $attributes['payroll_period_id'])->pay_date->toDateString(),
            'run_type' => PayrollRun::Regular,
        ];
    }
}
