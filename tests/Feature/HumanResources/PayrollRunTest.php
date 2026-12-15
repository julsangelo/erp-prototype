<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeCompensation;
use App\Models\PayrollComponent;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollStatutoryRuleVersion;
use App\Models\User;
use App\Support\EmployeeSensitiveRecords;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\TimekeepingFixtures;
use Tests\TestCase;

class PayrollRunTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_regular_run_uses_the_group_calendar_and_is_unique_within_its_company_period(): void
    {
        $this->withoutVite();
        $period = PayrollPeriod::factory()->create();
        $foreignCompany = Company::create(['name' => 'Other company']);
        $foreignGroup = PayrollGroup::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignPeriod = PayrollPeriod::factory()->create(['payroll_group_id' => $foreignGroup->id]);
        $foreignRun = PayrollRun::factory()->create(['payroll_period_id' => $foreignPeriod->id]);
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->get(route('hr.payroll-runs.create', ['group' => $period->payroll_group_id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('hr/payroll-runs/create')
                ->has('groups', 1)->where('periods.data.0.id', $period->id));
        $this->get(route('hr.payroll-runs.create', ['group' => $foreignGroup->id]))->assertNotFound();
        $this->post(route('hr.payroll-runs.store'), $this->payload($foreignPeriod))->assertNotFound();
        $this->get(route('hr.payroll-runs.show', $foreignRun))->assertNotFound();

        $result = $this->post(route('hr.payroll-runs.store'), $this->payload($period));
        $run = PayrollRun::query()->where('company_id', Company::current()->id)->sole();
        $result->assertSessionHasNoErrors()->assertRedirectToRoute('hr.payroll-runs.show', $run);
        $this->assertDatabaseHas('payroll_runs', [
            'id' => $run->id, 'state' => 'draft', 'revision' => 1, 'payroll_period_id' => $period->id,
            'payroll_group_id' => $period->payroll_group_id,
            'source_cutoff_revision' => null, 'frozen_summary' => null,
        ]);
        $this->assertSame($period->pay_date->toDateString(), $run->pay_date->toDateString());
        $this->assertDatabaseHas('activity_log', ['event' => 'hr.payroll.run.created', 'properties' => null]);
        $this->post(route('hr.payroll-runs.store'), $this->payload($period))->assertSessionHasErrors('payroll_period_id');
        $this->get(route('hr.payroll-runs.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('hr/payroll-runs/index')->where('runs.total', 1)->where('runs.data.0.id', $run->id));

        $anotherPeriod = PayrollPeriod::factory()->create();
        $this->post(route('hr.payroll-runs.store'), $this->payload($anotherPeriod))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('payroll_runs', 3);
    }

    public function test_supplemental_and_adjustment_runs_require_reasons_and_scope_original_runs(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $period = PayrollPeriod::factory()->create();
        $regular = PayrollRun::factory()->create(['payroll_period_id' => $period->id]);
        $unrelated = PayrollRun::factory()->create();
        $url = route('hr.payroll-runs.store');
        $supplemental = [...$this->payload($period), 'run_type' => 'supplemental', 'pay_date' => '2027-01-22'];
        $adjustment = [...$supplemental, 'run_type' => 'adjustment', 'reason' => 'Late input'];

        $this->post($url, [...$supplemental, 'reason' => '  '])->assertSessionHasErrors('reason');
        $this->post($url, $adjustment)->assertSessionHasErrors('original_run_id');
        $this->post($url, [...$adjustment, 'original_run_id' => $unrelated->id])->assertNotFound();

        foreach (['One-time input', 'Additional hours'] as $reason) {
            $this->post($url, [...$supplemental, 'reason' => $reason])->assertSessionHasNoErrors();
        }
        $this->post($url, [...$adjustment, 'original_run_id' => $regular->id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_runs', [
            'run_type' => 'adjustment', 'reason' => 'Late input', 'original_run_id' => $regular->id, 'state' => 'draft',
        ]);
        $this->assertSame(2, PayrollRun::query()->where('run_type', 'supplemental')->count());
    }

    public function test_period_cutoff_revision_and_pay_date_must_match_the_selected_calendar(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $period = PayrollPeriod::factory()->create();
        $other = PayrollPeriod::factory()->create();
        $url = route('hr.payroll-runs.store');
        $payload = $this->payload($period);

        $this->post($url, [...$payload, 'payroll_group_id' => $other->payroll_group_id])->assertNotFound();
        $this->post($url, [...$payload, 'source_cutoff_period_id' => $other->id])->assertNotFound();
        $this->post($url, [...$payload, 'source_cutoff_revision' => str_repeat('a', 64)])->assertSessionHasErrors('source_cutoff_revision');
        $this->post($url, [...$payload, 'pay_date' => '2027-01-31'])->assertSessionHasErrors('pay_date');
        $this->post($url, [...$payload, 'state' => 'calculated'])->assertSessionHasErrors('state');
        $this->assertDatabaseCount('payroll_runs', 0);
    }

    public function test_draft_readiness_reports_real_blockers_and_masks_employee_details_for_viewers(): void
    {
        $this->withoutVite();
        $officer = User::factory()->withRole('payroll_officer')->create();
        [$group, $period, $employee] = TimekeepingFixtures::cutoff(User::factory()->withRole('department_head')->create());
        PayrollComponent::factory()->create(['code' => 'BASIC', 'tax_treatment' => 'unknown', 'contribution_treatment' => 'unknown']);
        $run = PayrollRun::factory()->create(['payroll_period_id' => $period->id]);
        $url = route('hr.payroll-runs.show', $run);
        $date = TimekeepingFixtures::Date;

        $this->actingAs($officer)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('hr/payroll-runs/show')->where('run.state', 'draft')->where('readiness.ready', false)
            ->where('readiness.employee_count', 1)->where('frozenSummary', null)
            ->where('readiness.issues', function ($issues) use ($employee, $date, $period): bool {
                $messages = collect($issues)->pluck('message');
                $payDate = $period->pay_date->toDateString();

                return $messages->contains("Configure the payroll group's overtime policy.")
                    && $messages->contains('Review and lock the timekeeping cutoff.')
                    && $messages->contains("Employee {$employee->employee_number} has no effective compensation on {$date}.")
                    && $messages->contains(fn (string $message): bool => str_contains($message, 'Tax identification number (TIN)'))
                    && $messages->contains('BASIC (2027-01-01) has unknown tax treatment.')
                    && $messages->contains('BASIC (2027-01-01) has unknown contribution-basis treatment.')
                    && $messages->contains("SSS is missing an effective employer liability contribution component on {$payDate}.")
                    && $messages->contains('SSS has no verified monthly statutory rule for '.$period->cutoff_start->format('Y-m').'.');
            }));

        $this->actingAs(User::factory()->withRole('finance')->create())->get($url)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('readiness.issues', function ($issues): bool {
                $issues = collect($issues);

                return $issues->whereNotNull('employee_id')->isEmpty()
                    && $issues->pluck('message')->contains('Employees with unresolved compensation: 1.')
                    && $issues->pluck('message')->contains('Employees with missing payroll identity fields: 1.');
            }));
        $this->get(route('hr.payroll-runs.create'))->assertForbidden();
        $this->post(route('hr.payroll-runs.store'), $this->payload($period))->assertForbidden();
        $this->actingAs(User::factory()->withRole('hr_officer')->create())->get($url)->assertForbidden();

        $period->update(['pay_date' => '2027-01-21']);
        $this->actingAs($officer)->get($url)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readiness.issues', fn ($issues): bool => collect($issues)->pluck('message')
                ->contains('The draft pay date no longer matches the payroll calendar.')));
    }

    public function test_complete_draft_inputs_pass_checks_without_producing_calculated_results(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $group = PayrollGroup::factory()->withPolicy()->create([
            'overtime_policy' => 'approved_only', 'lateness_policy' => 'actual_time',
            'holiday_rest_day_policy' => 'higher_premium', 'negative_net_policy' => 'hold',
        ]);
        $period = PayrollPeriod::factory()->create(['payroll_group_id' => $group->id]);
        $employee = Employee::factory()->active()->create(['payroll_group_id' => $group->id]);
        EmployeeCompensation::factory()->for($employee)->create();
        app(EmployeeSensitiveRecords::class)->save($employee, EmployeeSensitiveRecords::PAYROLL_DETAILS, [
            'tin' => '123456789', 'sss' => '1234567890', 'philhealth' => '123456789012', 'pag_ibig' => '012345678901',
        ]);
        $basic = PayrollComponent::factory()->create();
        foreach (['sss', 'philhealth', 'pag_ibig', 'bir'] as $agency) {
            PayrollStatutoryRuleVersion::factory()->verified()->create([
                'agency' => $agency,
                'rule_type' => $agency === 'bir' ? 'compensation_withholding' : 'contribution',
                'table_frequency' => $agency === 'bir' ? $group->frequency : 'monthly',
                'distribution' => $agency === 'bir' ? 'per_period' : 'month_end',
                'earning_treatments' => [['component_id' => $basic->id, 'treatment' => 'included']],
            ]);
        }
        foreach (['sss', 'philhealth', 'pag_ibig'] as $scheme) {
            foreach (['employee_contribution' => 'deduction', 'employer_contribution' => 'employer_liability'] as $category => $classification) {
                PayrollComponent::factory()->create([
                    'category' => $category, 'classification' => $classification, 'contribution_scheme' => $scheme,
                    'tax_treatment' => 'not_applicable', 'contribution_treatment' => 'not_applicable',
                ]);
            }
        }
        $this->post(route('hr.payroll-runs.store'), $this->payload($period))->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $revision = str_repeat('a', 64);
        $period->forceFill([
            'pay_date' => '2027-01-21',
            'locked_at' => now(),
            'timekeeping_snapshot' => json_encode([
                'ready' => true, 'revision' => $revision,
                'days' => [['employee_id' => $employee->id, 'work_date' => '2027-01-11']],
            ], JSON_THROW_ON_ERROR),
        ])->save();

        $this->get(route('hr.payroll-runs.show', $run))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('canRefreshInputs', true)->where('readiness.ready', false)->where('sourceCutoffRevision', null));
        $refresh = route('hr.payroll-runs.refresh-inputs', $run);
        $this->patch($refresh, ['revision' => 1])->assertSessionHasNoErrors();
        $this->patch($refresh, ['revision' => 1])->assertSessionHasErrors('revision');
        $this->assertSame($revision, $run->refresh()->source_cutoff_revision);
        $this->assertSame('2027-01-21', $run->pay_date->toDateString());
        $this->assertSame(2, $run->revision);
        $this->get(route('hr.payroll-runs.show', $run))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('readiness.ready', true)->has('readiness.issues', 0)
            ->where('sourceCutoffRevision', $revision)->where('run.state', 'draft')->where('frozenSummary', null));

        $run->forceFill(['state' => 'calculated', 'frozen_summary' => ['employee_count' => 1, 'private_source' => 'ignored']])->save();
        $this->patch($refresh, ['revision' => 2])->assertSessionHasErrors('revision');
        $this->get(route('hr.payroll-runs.show', $run))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('run.state', 'calculated')->where('readiness', null)
            ->where('frozenSummary', ['employee_count' => 1]));
    }

    /** @return array{payroll_group_id: int, payroll_period_id: int, run_type: string} */
    private function payload(PayrollPeriod $period): array
    {
        return [
            'payroll_group_id' => $period->payroll_group_id,
            'payroll_period_id' => $period->id,
            'run_type' => 'regular',
        ];
    }
}
