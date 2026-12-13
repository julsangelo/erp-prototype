<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\PayrollStatutoryRuleVersion;
use Illuminate\Database\Seeder;

class PayrollStatutoryRuleVersionSeeder extends Seeder
{
    public function run(): void
    {
        $identity = [
            'company_id' => Company::current()->id,
            'agency' => 'philhealth',
            'table_frequency' => 'monthly',
            'effective_from' => '2025-01-01',
            'effective_until' => '2025-12-31',
        ];
        if (PayrollStatutoryRuleVersion::query()->where($identity)->exists()) {
            return;
        }

        $version = new PayrollStatutoryRuleVersion;
        $version->forceFill([
            ...$identity,
            'rule_type' => 'contribution',
            'distribution' => 'month_to_date',
            'rounding_mode' => 'half_up',
            'rounding_scale' => 2,
            'source_url' => 'https://www.philhealth.gov.ph/circulars/2020/circ2020-0005.pdf',
            'source_published_on' => '2020-03-05',
            'source_reference' => 'PhilHealth Advisory 2025-0002 and PhilHealth Circular 2020-0005',
            'source_effective_on' => '2025-01-01',
            'source_coverage_until' => '2025-12-31',
            'brackets' => [[
                'lower' => '0.00', 'upper' => null, 'basis_floor' => '10000.00', 'basis_cap' => '100000.00',
                'employee_rate' => '0.025', 'employer_rate' => '0.025',
            ]],
        ])->save();
    }
}
