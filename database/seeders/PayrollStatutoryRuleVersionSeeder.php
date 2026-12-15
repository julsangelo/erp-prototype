<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\PayrollStatutoryRuleVersion;
use Illuminate\Database\Seeder;

class PayrollStatutoryRuleVersionSeeder extends Seeder
{
    public function run(): void
    {
        $versions = [
            [
                'effective_from' => '2025-01-01',
                'effective_until' => '2025-12-31',
                'source_url' => 'https://www.philhealth.gov.ph/circulars/2020/circ2020-0005.pdf',
                'source_published_on' => '2020-03-05',
                'source_reference' => 'PhilHealth Advisory 2025-0002 and PhilHealth Circular 2020-0005',
                'source_effective_on' => '2025-01-01',
                'source_coverage_until' => '2025-12-31',
            ],
            [
                'effective_from' => '2026-01-01',
                'effective_until' => '2026-12-31',
                'source_url' => 'https://pia.gov.ph/news/philhealth-sets-5-premium-contribution-rate-for-2026/',
                'source_published_on' => '2026-05-14',
                'source_reference' => 'PhilHealth 2026 contribution advisory announced 2026-05-06, as reported by the Philippine Information Agency on 2026-05-14',
                'source_effective_on' => '2026-01-01',
                'source_coverage_until' => '2026-12-31',
            ],
            [
                'effective_from' => '2027-01-01',
                'effective_until' => '2027-01-31',
                'source_url' => 'https://pia.gov.ph/news/philhealth-sets-5-premium-contribution-rate-for-2026/',
                'source_published_on' => '2026-05-14',
                'source_reference' => 'Provisional January 2027 demo carry-forward of 2026 PhilHealth figures; 2027 contribution coverage is not yet published',
                'source_effective_on' => '2026-01-01',
                'source_coverage_until' => '2026-12-31',
            ],
        ];

        foreach ($versions as $source) {
            $identity = [
                'company_id' => Company::current()->id,
                'agency' => 'philhealth',
                'table_frequency' => 'monthly',
                'effective_from' => $source['effective_from'],
                'effective_until' => $source['effective_until'],
            ];
            if (PayrollStatutoryRuleVersion::query()->where($identity)->exists()) {
                continue;
            }

            (new PayrollStatutoryRuleVersion)->forceFill([
                ...$identity,
                'rule_type' => 'contribution',
                'distribution' => 'month_to_date',
                'rounding_mode' => 'half_up',
                'rounding_scale' => 2,
                ...$source,
                'brackets' => [[
                    'lower' => '0.00', 'upper' => null, 'basis_floor' => '10000.00', 'basis_cap' => '100000.00',
                    'employee_rate' => '0.025', 'employer_rate' => '0.025',
                ]],
            ])->save();
        }
    }
}
