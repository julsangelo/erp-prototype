<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\EmploymentClassification;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Support\PayrollPolicy;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PayrollGroupTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_payroll_officer_can_save_an_incomplete_group_and_complete_its_policy(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $payload = $this->groupPayload();

        $this->post(route('hr.payroll-groups.store'), ['code' => ' sem ', ...$payload])->assertSessionHasNoErrors();
        $group = PayrollGroup::query()->where('code', 'SEM')->sole();
        $this->get(route('hr.payroll-groups.show', $group))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('hr/payroll-groups')
                ->where('policyComplete', false)->where('group.proration_method', null)->where('group.scheduled_hours', null));

        $policy = [
            'proration_method' => 'scheduled_hours', 'scheduled_days' => '11.0625', 'scheduled_hours' => '88.0625',
            'holiday_treatment' => 'include_scheduled', 'rounding_mode' => 'half_even', 'rounding_scale' => '0',
        ];
        $this->patch(route('hr.payroll-groups.update', $group), [...$payload, ...$policy])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.payroll-groups.show', $group);
        $this->get(route('hr.payroll-groups.show', $group))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('policyComplete', true)
                ->where('group.scheduled_days', '11.0625')->where('group.scheduled_hours', '88.0625')
                ->where('group.rounding_scale', 0)->where('group.pay_basis', 'hourly'));
        $this->assertTrue(app(PayrollPolicy::class)->requireForCalculation($group->id)->is($group));
        $this->assertDatabaseHas('activity_log', ['event' => 'hr.payroll.group.updated', 'properties' => null]);
    }

    public function test_run_policy_inputs_are_validated_and_persisted_with_the_payroll_group(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $group = PayrollGroup::factory()->withPolicy()->create();
        $policy = [
            'overtime_policy' => 'approved_only', 'lateness_policy' => 'actual_time',
            'holiday_rest_day_policy' => 'higher_premium', 'negative_net_policy' => 'hold',
        ];
        $url = route('hr.payroll-groups.update', $group);
        $this->patch($url, [...$this->groupPayload(), ...$policy, 'overtime_policy' => 'automatic'])
            ->assertSessionHasErrors('overtime_policy');
        $this->patch($url, [...$this->groupPayload(), ...$policy])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('payroll_groups', ['id' => $group->id, ...$policy]);
        $this->get(route('hr.payroll-groups.show', $group))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('runPolicyComplete', true)->where('group.holiday_rest_day_policy', 'higher_premium'));
    }

    public function test_missing_policy_blocks_calculation(): void
    {
        $group = PayrollGroup::factory()->create();

        $this->expectException(ValidationException::class);

        app(PayrollPolicy::class)->requireForCalculation($group->id);
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidSettings(): array
    {
        return [
            'unsupported pay basis' => ['pay_basis', 'piece_rate'],
            'unsupported frequency' => ['frequency', 'fortnightly'],
            'unsupported currency' => ['currency', 'USD'],
            'unsupported proration' => ['proration_method', 'fixed_divisor'],
            'unsupported holiday treatment' => ['holiday_treatment', 'automatic'],
            'unsupported rounding' => ['rounding_mode', 'automatic'],
            'out of range scale' => ['rounding_scale', 5],
            'zero scheduled days' => ['scheduled_days', '0.0000'],
            'too many decimal places' => ['scheduled_hours', '8.00001'],
            'scientific notation' => ['scheduled_hours', '1e2'],
            'floating point JSON value' => ['scheduled_hours', 12.5],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_rejects_unsupported_settings_and_inexact_amounts(string $field, mixed $value): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->postJson(route('hr.payroll-groups.store'), ['code' => 'INVALID', ...$this->groupPayload(), $field => $value])
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('payroll_groups', 0);
    }

    public function test_payroll_codes_are_company_unique_and_foreign_group_ids_return_not_found(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $other = Company::create(['name' => 'Other company']);
        $foreign = PayrollGroup::factory()->withPolicy()->create(['code' => 'SEM', 'company_id' => $other->id]);

        $this->post(route('hr.payroll-groups.store'), ['code' => 'SEM', ...$this->groupPayload()])->assertSessionHasNoErrors();
        $this->post(route('hr.payroll-groups.store'), ['code' => ' sem ', ...$this->groupPayload()])->assertSessionHasErrors('code');
        $this->get(route('hr.payroll-groups.show', $foreign))->assertNotFound();
        $this->patch(route('hr.payroll-groups.update', $foreign))->assertNotFound();
        $this->post(route('hr.payroll-groups.periods.store', $foreign))->assertNotFound();

        $this->get(route('hr.payroll-groups.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('groups.total', 1)->where('groups.data.0.code', 'SEM'));

        $this->expectException(ModelNotFoundException::class);
        app(PayrollPolicy::class)->requireForCalculation($foreign->id);
    }

    public function test_group_calendars_accept_adjacent_cutoffs_across_year_and_month_boundaries(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $group = PayrollGroup::factory()->create(['frequency' => 'weekly']);
        $other = PayrollGroup::factory()->create(['frequency' => 'weekly']);
        $first = $this->dates('2026-12-25', '2026-12-31', '2027-01-04');
        $next = $this->dates('2027-01-01', '2027-01-07', '2027-01-11');

        $this->post(route('hr.payroll-groups.periods.store', $group), $first)->assertSessionHasNoErrors();
        $this->post(route('hr.payroll-groups.periods.store', $group), $next)->assertSessionHasNoErrors();
        $this->post(route('hr.payroll-groups.periods.store', $other), $first)->assertSessionHasNoErrors();

        $this->get(route('hr.payroll-groups.show', $group))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('periods.total', 2)
                ->where('periods.data.0.cutoff_start', '2027-01-01')->where('periods.data.1.cutoff_end', '2026-12-31')
                ->where('periods.data.1.pay_date', '2027-01-04'));
    }

    public function test_period_edits_skip_the_current_record_but_reject_an_inclusive_overlap(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $first = PayrollPeriod::factory()->create();
        $next = PayrollPeriod::factory()->create([
            'payroll_group_id' => $first->payroll_group_id, ...$this->dates('2027-01-16', '2027-01-31', '2027-02-05'),
        ]);
        $groupId = $first->payroll_group_id;
        $edit = route('hr.payroll-groups.periods.update', [$groupId, $next->id]);

        $this->post(route('hr.payroll-groups.periods.store', $groupId), $this->dates('2027-01-15', '2027-01-15', '2027-01-20'))
            ->assertSessionHasErrors('cutoff_start');
        $this->patch($edit, $this->dates('2027-01-15', '2027-01-31', '2027-02-05'))->assertSessionHasErrors('cutoff_start');
        $this->patch($edit, $this->dates('2027-01-16', '2027-01-31', '2027-02-06'))
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.payroll-groups.show', $groupId);

        $this->assertDatabaseCount('payroll_periods', 2);
        $this->assertSame('2027-02-06', $next->refresh()->pay_date->toDateString());
    }

    public function test_period_cannot_be_edited_through_a_different_group(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $period = PayrollPeriod::factory()->create();
        $group = PayrollGroup::factory()->create();

        $this->patch(route('hr.payroll-groups.periods.update', [$group, $period]), [])->assertNotFound();
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function invalidDates(): array
    {
        return [
            'impossible date' => ['2027-02-01', '2027-02-28', '2027-02-29', 'pay_date'],
            'pay date before cutoff end' => ['2026-12-26', '2027-01-01', '2026-12-31', 'pay_date'],
            'inverted cutoff' => ['2027-02-01', '2027-01-31', '2027-02-05', 'cutoff_end'],
        ];
    }

    #[DataProvider('invalidDates')]
    public function test_invalid_calendar_dates_are_rejected(string $start, string $end, string $pay, string $field): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $group = PayrollGroup::factory()->create();

        $this->post(route('hr.payroll-groups.periods.store', $group), $this->dates($start, $end, $pay))->assertSessionHasErrors($field);

        $this->assertDatabaseCount('payroll_periods', 0);
    }

    public function test_basic_hr_readiness_excludes_payroll_policy_and_the_permissions_are_independent(): void
    {
        $this->withoutVite();
        $hr = User::factory()->withRole('hr_officer')->create();
        $payroll = User::factory()->withRole('payroll_officer')->create();
        $group = PayrollGroup::factory()->withPolicy()->create();
        EmploymentClassification::factory()->create();

        $this->actingAs($hr)->get(route('hr.overview'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('hasActiveEmploymentClassification', true)
                ->missing('groups')->missing('group')->missing('policyComplete')->missing('periods'));
        $this->get(route('hr.payroll-groups.show', $group))->assertForbidden();
        $this->patch(route('hr.payroll-groups.update', $group), $this->groupPayload())->assertForbidden();
        $this->actingAs($payroll)->get(route('hr.employment-classifications.index'))->assertForbidden();
        $this->get(route('hr.payroll-groups.index'))->assertOk();
    }

    /** @return array<string, string> */
    private function groupPayload(): array
    {
        return ['name' => 'Production', 'currency' => 'PHP', 'timezone' => 'Asia/Manila', 'pay_basis' => 'hourly', 'frequency' => 'semi_monthly'];
    }

    /** @return array{cutoff_start: string, cutoff_end: string, pay_date: string} */
    private function dates(string $start, string $end, string $pay): array
    {
        return ['cutoff_start' => $start, 'cutoff_end' => $end, 'pay_date' => $pay];
    }
}
