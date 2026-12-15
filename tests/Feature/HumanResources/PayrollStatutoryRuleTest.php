<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\PayrollComponent;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryRuleVersion;
use App\Models\User;
use App\Support\PayrollStatutoryRules;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PayrollStatutoryRuleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_verification_records_the_source_and_locks_content_against_in_place_edits(): void
    {
        $this->withoutVite();
        $officer = User::factory()->withRole('payroll_officer')->create();
        $earning = PayrollComponent::factory()->create(['effective_from' => '2025-01-01']);
        $payload = [
            ...self::philHealthPayload(),
            'earning_treatments' => [['component_id' => $earning->id, 'treatment' => 'included']],
        ];

        $this->actingAs($officer)->post(route('hr.payroll-rules.store'), $payload)->assertSessionHasNoErrors();
        $version = PayrollStatutoryRuleVersion::query()->sole();
        $this->patch(route('hr.payroll-rules.verify', $version), self::review())->assertSessionHasNoErrors();

        $this->assertSame($officer->id, $version->refresh()->verified_by);
        $this->assertNotNull($version->verified_at);
        $this->assertDatabaseHas('activity_log', ['event' => 'hr.payroll.rules.verified', 'properties' => null]);
        $this->get(route('hr.payroll-rules.show', $version))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('hr/payroll-rules')->where('version.status', 'verified')
            ->where('version.source_url', $payload['source_url'])
            ->where('version.source_coverage_until', '2025-12-31')
            ->where('version.brackets.0.employee_rate', '0.02500000')
            ->where('version.earning_treatments.0.component_id', $earning->id));
        $this->patch(route('hr.payroll-rules.update', $version), [...$payload, 'revision' => 1])->assertSessionHasErrors('revision');

        $this->expectException(LogicException::class);
        $version->forceFill(['source_reference' => 'Attempted change'])->save();
    }

    public function test_verified_overlap_is_rejected_and_an_exact_correction_retires_the_old_version(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $payload = self::philHealthPayload();
        $this->post(route('hr.payroll-rules.store'), $payload)->assertSessionHasNoErrors();
        $original = PayrollStatutoryRuleVersion::query()->sole();
        $this->patch(route('hr.payroll-rules.verify', $original), self::review())->assertSessionHasNoErrors();
        $publishedBrackets = $original->refresh()->brackets;
        $this->post(route('hr.payroll-rules.store'), $payload)->assertSessionHasNoErrors();
        $correction = PayrollStatutoryRuleVersion::query()->latest('id')->firstOrFail();

        $this->patch(route('hr.payroll-rules.verify', $correction), self::review())->assertSessionHasErrors('verification_notes');
        $this->patch(route('hr.payroll-rules.verify', $correction), [
            ...self::review(), 'replace_version_id' => $original->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame('retired', $original->refresh()->status);
        $this->assertSame($publishedBrackets, $original->brackets);
        $this->assertSame('verified', $correction->refresh()->status);
        $this->assertSame($original->id, $correction->replaces_version_id);
    }

    #[TestWith([0.025])]
    #[TestWith(['0.025000001'])]
    #[TestWith(['2.5e-2'])]
    #[TestWith(['1.00000001'])]
    public function test_rates_require_exact_decimal_strings_with_at_most_eight_places(mixed $rate): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $payload = self::philHealthPayload();
        $payload['brackets'][0]['employee_rate'] = $rate;

        $this->postJson(route('hr.payroll-rules.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('brackets.0.employee_rate');
    }

    public function test_earnings_in_a_synthetic_annual_exemption_group_share_one_exact_cap(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        [$first, $second] = PayrollComponent::factory()->count(2)->create()->modelKeys();
        $firstTreatment = ['component_id' => $first, 'treatment' => 'annual_exemption', 'exemption_group' => 'SYNTHETIC', 'annual_cap' => '70.5'];
        $secondTreatment = [...$firstTreatment, 'component_id' => $second, 'annual_cap' => '70.51'];
        $payload = [
            'agency' => 'bir', 'table_frequency' => 'monthly',
            'effective_from' => '2027-01-01', 'effective_until' => '2027-01-31',
            'distribution' => 'per_period', 'rounding_mode' => 'half_up', 'rounding_scale' => 2,
        ];

        $this->post(route('hr.payroll-rules.store'), [...$payload, 'earning_treatments' => [$firstTreatment, $secondTreatment]])
            ->assertSessionHasErrors('earning_treatments.1.annual_cap');
        $this->post(route('hr.payroll-rules.store'), [
            ...$payload, 'earning_treatments' => [$firstTreatment, [...$secondTreatment, 'annual_cap' => '70.50']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['70.50', '70.50'], array_column(PayrollStatutoryRuleVersion::query()->sole()->earning_treatments, 'annual_cap'));
    }

    public function test_rules_with_missing_source_or_insufficient_coverage_cannot_be_verified(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $this->post(route('hr.payroll-rules.store'), [
            ...self::philHealthPayload(), 'source_reference' => null, 'source_coverage_until' => '2025-11-30',
        ])->assertSessionHasNoErrors();
        $version = PayrollStatutoryRuleVersion::query()->sole();

        $this->patch(route('hr.payroll-rules.verify', $version), self::review())
            ->assertSessionHasErrors(['source_reference', 'source_coverage_until']);

        $this->assertSame('draft', $version->refresh()->status);
    }

    public function test_readiness_rejects_unverified_gapped_and_ambiguous_rules_at_date_edges(): void
    {
        $run = PayrollRun::factory()->create();
        $company = Company::current();
        $service = app(PayrollStatutoryRules::class);
        PayrollStatutoryRuleVersion::factory()->verified()->create(['effective_until' => '2026-12-31', 'effective_from' => '2026-12-01']);
        $this->assertContains('SSS has no verified monthly statutory rule for 2027-01.', $service->readinessIssues($company, $run));
        PayrollStatutoryRuleVersion::factory()->create();

        $this->assertContains('SSS has no verified monthly statutory rule for 2027-01.', $service->readinessIssues($company, $run));
        PayrollStatutoryRuleVersion::factory()->verified()->create();
        $run->pay_date = '2027-02-05';
        $issues = $service->readinessIssues($company, $run);
        $this->assertNotContains('SSS has no verified monthly statutory rule for 2027-01.', $issues);
        $this->assertContains('BIR has no verified semi_monthly statutory rule for 2027-02-05.', $issues);

        PayrollStatutoryRuleVersion::factory()->verified()->create();
        $this->assertContains('SSS has overlapping verified monthly statutory rules for 2027-01.', $service->readinessIssues($company, $run));
    }

    public function test_foreign_versions_and_foreign_earning_ids_are_not_found(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $other = Company::create(['name' => 'Other company']);
        $foreign = PayrollStatutoryRuleVersion::factory()->create(['company_id' => $other->id]);
        $earning = PayrollComponent::factory()->create(['company_id' => $other->id]);

        $this->get(route('hr.payroll-rules.show', $foreign))->assertNotFound();
        $this->patch(route('hr.payroll-rules.verify', $foreign), self::review())->assertNotFound();
        $this->post(route('hr.payroll-rules.store'), [
            ...self::philHealthPayload(),
            'earning_treatments' => [['component_id' => $earning->id, 'treatment' => 'included']],
        ])->assertNotFound();
    }

    public function test_finance_can_read_the_version_and_cannot_edit_it(): void
    {
        $this->withoutVite();
        $version = PayrollStatutoryRuleVersion::factory()->create();

        $this->actingAs(User::factory()->withRole('finance')->create())
            ->get(route('hr.payroll-rules.show', $version))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('version.id', $version->id)->has('earnings', 0));
        $this->patch(route('hr.payroll-rules.update', $version))->assertForbidden();
    }

    /** @return array{revision: int, verification_notes: string} */
    private static function review(): array
    {
        return ['revision' => 1, 'verification_notes' => 'Reviewed reference, period, salary floor, cap and employee and employer shares.'];
    }

    /** @return array<string, mixed> */
    private static function philHealthPayload(): array
    {
        return [
            'agency' => 'philhealth', 'table_frequency' => 'monthly',
            'effective_from' => '2025-01-01', 'effective_until' => '2025-12-31',
            'distribution' => 'month_to_date', 'rounding_mode' => 'half_up', 'rounding_scale' => 2,
            'source_url' => 'https://www.philhealth.gov.ph/circulars/2020/circ2020-0005.pdf',
            'source_reference' => 'PhilHealth Advisory 2025-0002 and Circular 2020-0005',
            'source_published_on' => '2020-03-05', 'source_effective_on' => '2025-01-01',
            'source_coverage_until' => '2025-12-31',
            'brackets' => [[
                'lower' => '0', 'upper' => null, 'basis_floor' => '10000.00', 'basis_cap' => '100000.00',
                'employee_rate' => '0.02500000', 'employer_rate' => '0.025',
            ]],
        ];
    }
}
