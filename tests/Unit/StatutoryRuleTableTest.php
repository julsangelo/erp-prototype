<?php

namespace Tests\Unit;

use App\Support\StatutoryRuleTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class StatutoryRuleTableTest extends TestCase
{
    public function test_synthetic_bracket_boundaries_are_exact_and_terminal_bracket_is_unbounded(): void
    {
        $rows = [
            ['lower' => '0', 'upper' => '10.01', 'employee_amount' => '0', 'employee_rate' => '0'],
            ['lower' => '10.010', 'employee_amount' => '1.20', 'employee_rate' => '0.00000001'],
        ];
        $this->assertSame([], StatutoryRuleTable::errors('bir', $rows));
        $this->assertSame($rows[0], StatutoryRuleTable::bracketFor($rows, '10.00'));
        $this->assertSame($rows[1], StatutoryRuleTable::bracketFor($rows, '10.01'));
        $this->assertSame($rows[1], StatutoryRuleTable::bracketFor($rows, '999999999999.99'));
        $this->assertNull(StatutoryRuleTable::bracketFor($rows, '-0.01'));
    }

    #[TestWith(['9.99'])]
    #[TestWith(['10.01'])]
    public function test_a_synthetic_table_rejects_gaps_and_overlaps(string $nextLower): void
    {
        $rows = [
            ['lower' => '0', 'upper' => '10', 'employee_amount' => '0', 'employee_rate' => '0'],
            ['lower' => $nextLower, 'employee_amount' => '1.20', 'employee_rate' => '0.01'],
        ];

        $this->assertArrayHasKey('brackets.1.lower', StatutoryRuleTable::errors('bir', $rows));
    }

    /** @return array<string, array{string, string, string, string, list<array<string, string>>, string, string}> */
    public static function publishedBracketExamples(): array
    {
        return [
            'SSS employer EC and separate regular SS shares' => [
                'https://www.sss.gov.ph/wp-content/uploads/2024/12/2025-SSS-Contribution-Table-rev.pdf',
                'Circular 2024-006, business employers and employees', '2025-01-01', 'sss',
                [[
                    'lower' => '0', 'upper' => '5250', 'employee_amount' => '250.00', 'employer_amount' => '500.00',
                    'ec_amount' => '10.00', 'employee_mpf' => '0.00', 'employer_mpf' => '0.00',
                ], [
                    'lower' => '5250', 'upper' => '5750', 'employee_amount' => '275.00', 'employer_amount' => '550.00',
                    'ec_amount' => '10.00', 'employee_mpf' => '0.00', 'employer_mpf' => '0.00',
                ]],
                '5250.00', '550.00',
            ],
            'PhilHealth employed member monthly basic salary floor and ceiling' => [
                'https://www.philhealth.gov.ph/advisories/2025/PA2025-0002.pdf',
                'Advisory 2025-0002 and Circular 2020-0005, employed direct contributors', '2025-01-01', 'philhealth',
                [[
                    'lower' => '0', 'basis_floor' => '10000.00', 'basis_cap' => '100000.00',
                    'employee_rate' => '0.025', 'employer_rate' => '0.025',
                ]],
                '100000.00', '100000.00',
            ],
            'Pag-IBIG employee rate at the first cent over 1500' => [
                'https://boi.gov.ph/wp-content/uploads/2024/03/2024-Cost-of-Doing-Business.pdf#page=19',
                'Pag-IBIG Circular 460, rates reproduced by the Board of Investments', '2024-02-01', 'pag_ibig',
                [[
                    'lower' => '0', 'upper' => '1500.01', 'employee_rate' => '0.01',
                    'employer_rate' => '0.02', 'basis_cap' => '10000.00',
                ], [
                    'lower' => '1500.01', 'employee_rate' => '0.02',
                    'employer_rate' => '0.02', 'basis_cap' => '10000.00',
                ]],
                '1500.01', '0.02',
            ],
            'BIR semi-monthly base tax at 16667' => [
                'https://bir-cdn.bir.gov.ph/local/pdf/Annex%20E%20RR%2011-2018.pdf',
                'Revenue Regulations 11-2018, Annex E, semi-monthly table excerpt', '2023-01-01', 'bir',
                [[
                    'lower' => '10417', 'upper' => '16667', 'employee_amount' => '0.00', 'employee_rate' => '0.15',
                ], [
                    'lower' => '16667', 'upper' => '33333', 'employee_amount' => '937.50', 'employee_rate' => '0.20',
                ]],
                '16667.00', '937.50',
            ],
        ];
    }

    /** @phpstan-param list<array{lower: string, upper?: string, employer_amount?: string, basis_cap?: string, employee_rate?: string, employee_amount?: string}> $rows */
    #[DataProvider('publishedBracketExamples')]
    public function test_bracket_lookup_preserves_published_boundary_values(
        string $sourceUrl,
        string $reference,
        string $effectiveFrom,
        string $agency,
        array $rows,
        string $basis,
        string $expected,
    ): void {
        $field = match ($agency) {
            'sss' => 'employer_amount',
            'philhealth' => 'basis_cap',
            'pag_ibig' => 'employee_rate',
            'bir' => 'employee_amount',
        };

        $this->assertSame($expected, StatutoryRuleTable::bracketFor($rows, $basis)[$field] ?? null, "{$reference}, {$effectiveFrom}, {$sourceUrl}");
    }

    public function test_synthetic_basis_cap_cannot_be_below_the_floor(): void
    {
        $rows = [[
            'lower' => '0', 'basis_floor' => '1.01', 'basis_cap' => '1.00',
            'employee_rate' => '0.02', 'employer_rate' => '0.02',
        ]];

        $this->assertArrayHasKey('brackets.0.basis_cap', StatutoryRuleTable::errors('philhealth', $rows));
    }
}
