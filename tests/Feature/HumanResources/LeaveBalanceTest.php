<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentClassification;
use App\Models\HolidayCalendarEntry;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\WorkShift;
use App\Support\LeaveBalance;
use App\Support\LeaveDuration;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class LeaveBalanceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2027-03-10 12:00:00', 'Asia/Manila'));
    }

    public function test_opening_and_adjustment_are_audited_and_keep_separate_banks(): void
    {
        $actor = User::factory()->withRole('hr_officer')->create();
        $employee = Employee::factory()->create();
        $annual = LeaveType::factory()->create(['code' => 'ANNUAL']);
        $personal = LeaveType::factory()->create(['code' => 'PERSONAL']);
        $url = route('hr.employees.leave-balances.store', $employee);
        $this->actingAs($actor);

        $opening = $this->entryPayload($annual);
        $this->post($url, $opening)->assertRedirectToRoute('hr.employees.leave-balances.show', $employee)->assertSessionHasNoErrors();
        $this->post($url, $opening)->assertSessionHasNoErrors();
        $adjustment = $this->entryPayload($annual, ['kind' => 'adjustment', 'days' => '-0.5', 'reason' => 'Opening import correction']);
        $this->post($url, $adjustment)->assertSessionHasNoErrors();
        $this->post($url, $adjustment)->assertSessionHasNoErrors();
        $this->post($url, $this->entryPayload($personal, ['days' => '3']))->assertSessionHasNoErrors();
        $this->post($url, $this->entryPayload($annual, ['days' => '4']))->assertSessionHasErrors('transaction');
        $this->post($url, $this->entryPayload($annual, ['kind' => 'adjustment', 'reason' => '']))->assertSessionHasErrors('reason');

        $this->assertDatabaseCount('leave_balance_entries', 3);
        $this->assertDatabaseHas(LeaveBalanceEntry::class, [
            'employee_id' => $employee->id, 'leave_type_id' => $annual->id, 'created_by' => $actor->id,
            'kind' => 'opening', 'credit_units' => 3, 'reason' => 'Verified opening balance',
        ]);
        $this->assertSame('2027-01-01', LeaveBalanceEntry::query()->where('kind', 'opening')->where('leave_type_id', $annual->id)->firstOrFail()->effective_on->toDateString());
        $this->assertDatabaseHas(LeaveBalanceEntry::class, [
            'employee_id' => $employee->id, 'leave_type_id' => $annual->id, 'created_by' => $actor->id,
            'kind' => 'adjustment', 'credit_units' => -1, 'reason' => 'Opening import correction',
        ]);
        $this->get(route('hr.employees.leave-balances.show', $employee))->assertInertia(
            fn (AssertableInertia $page) => $page->component('hr/leave-balances')->where('selectedEmployee.id', $employee->id)
                ->where('banks.0.available_units', 2)->where('banks.1.available_units', 6)
                ->has('ledger.data', 3)->missing('ledger.data.0.transaction_key'),
        );
    }

    public function test_reservations_are_consumed_once_and_cancel_safely_even_after_deactivation(): void
    {
        $employee = Employee::factory()->active()->create();
        $type = LeaveType::factory()->create();
        $actor = User::factory()->create();
        $balance = app(LeaveBalance::class);
        $balance->recordManual($employee, $type, 'opening', 3, '2027-01-01', 'Opening', 'opening', $actor->id);
        $reserved = $balance->reserve($employee, $type, 'R1', 2, '2027-01-02');
        $this->assertSame($reserved->id, $balance->reserve($employee, $type, 'R1', 2, '2027-01-02')->id);
        $this->assertSame([3, 0, 2], $this->totals($employee, $type));
        $this->invalid('days', fn () => $balance->reserve($employee, $type, 'R2', 2, '2027-01-02'));
        $approved = $balance->approve($employee, $type, 'R1', '2027-01-03');
        $this->assertSame($approved->id, $balance->approve($employee, $type, 'R1', '2027-01-03')->id);
        $this->assertSame([3, 2, 0], $this->totals($employee, $type));
        $balance->reserve($employee, $type, 'R3', 1, '2027-01-03');
        $balance->cancel($employee, $type, 'R3', '2027-01-03');
        $this->invalid('transaction', fn () => $balance->approve($employee, $type, 'R3', '2027-01-03'));
        $type->update(['is_active' => false]);
        $this->invalid('leave_type', fn () => $balance->reserve($employee, $type, 'R4', 1, '2027-01-04'));
        $cancelled = $balance->cancel($employee, $type, 'R1', '2027-01-04');
        $this->assertSame($cancelled->id, $balance->cancel($employee, $type, 'R1', '2027-01-04')->id);
        $this->assertSame([3, 0, 0], $this->totals($employee, $type));
        $this->assertDatabaseCount('leave_balance_entries', 6);
        $this->assertDatabaseHas(LeaveBalanceEntry::class, ['id' => $approved->id, 'kind' => 'approval', 'reserved_units' => -2, 'consumed_units' => 2]);

        $this->actingAs(User::factory()->withRole('hr_officer')->create())
            ->get(route('hr.employees.leave-balances.show', $employee))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('banks.0.is_active', false)->has('ledger.data', 6));
    }

    public function test_unpaid_leave_tracks_duration_without_using_a_paid_bank(): void
    {
        $employee = Employee::factory()->active()->create();
        $paid = LeaveType::factory()->create();
        $unpaid = LeaveType::factory()->unpaid()->create();
        $balance = app(LeaveBalance::class);
        $actor = User::factory()->create();
        $balance->recordManual($employee, $paid, 'opening', 2, '2027-01-01', 'Opening', 'opening', $actor->id);
        $balance->reserve($employee, $unpaid, 'U1', 5, '2027-01-02');
        $approval = $balance->approve($employee, $unpaid, 'U1', '2027-01-03');

        $this->assertSame([2, 0, 0], $this->totals($employee, $paid));
        $this->assertSame([0, 0, 0], $this->totals($employee, $unpaid));
        $this->assertDatabaseHas(LeaveBalanceEntry::class, ['id' => $approval->id, 'kind' => 'approval', 'quantity_units' => 5, 'consumed_units' => 0]);
    }

    public function test_automation_obeys_accrual_rollover_and_expiry_boundaries_and_replay(): void
    {
        $employee = Employee::factory()->active()->create();
        $actor = User::factory()->create();
        $type = LeaveType::factory()->create([
            'policy_starts_on' => '2027-01-01', 'accrual_frequency' => 'monthly', 'accrual_units' => 1,
            'carryover_month' => 2, 'carryover_limit_units' => 4, 'carryover_expiry_days' => 10,
        ]);
        $balance = app(LeaveBalance::class);
        $balance->recordManual($employee, $type, 'opening', 9, '2026-12-31', 'Verified opening', 'opening', $actor->id);
        $balance->process($employee, $type, '2027-01-31');
        $balance->process($employee, $type, '2027-01-31');
        $this->assertSame([10, 0, 0], $this->totals($employee, $type));
        $balance->process($employee, $type, '2027-02-01');
        $balance->process($employee, $type, '2027-02-01');
        $this->assertSame([5, 0, 0], $this->totals($employee, $type));
        $balance->reserve($employee, $type, 'Carryover hold', 1, '2027-02-05');
        $balance->process($employee, $type, '2027-02-10');
        $this->assertSame([5, 0, 1], $this->totals($employee, $type));
        $balance->process($employee, $type, '2027-02-11');
        $balance->process($employee, $type, '2027-02-11');
        $this->assertSame([2, 0, 1], $this->totals($employee, $type));
        $balance->cancel($employee, $type, 'Carryover hold', '2027-02-12');
        $this->assertSame([1, 0, 0], $this->totals($employee, $type));
        $this->assertSame(2, LeaveBalanceEntry::query()->where('kind', 'accrual')->count());
        $carryover = LeaveBalanceEntry::query()->where('kind', 'carryover')->sole();
        $this->assertSame('2027-02-01', $carryover->effective_on->toDateString());
        $this->assertSame('2027-02-11', $carryover->expires_on?->toDateString());
        $this->assertSame(4, $carryover->credit_units);
        $expiries = LeaveBalanceEntry::query()->where('kind', 'expiry')->orderBy('id')->get();
        $this->assertSame(['2027-02-01', '2027-02-11', '2027-02-12'],
            $expiries->map(fn (LeaveBalanceEntry $entry): string => $entry->effective_on->toDateString())->all());
        $this->assertSame([-10, -3, -1], $expiries->pluck('credit_units')->all());
    }

    public function test_scheduled_accrual_uses_effective_classification_and_minimum_service(): void
    {
        $employee = Employee::factory()->active()->create(['hire_date' => '2027-01-15']);
        $eligible = EmploymentClassification::factory()->create();
        EmploymentAssignment::factory()->for($employee)->create([
            'effective_from' => '2027-03-01', 'employment_classification_id' => $eligible->id,
        ]);
        $type = LeaveType::factory()->create([
            'policy_starts_on' => '2027-01-01', 'accrual_frequency' => 'monthly', 'accrual_units' => 1,
            'employment_classification_id' => $eligible->id, 'minimum_service_days' => 30,
        ]);
        $balance = app(LeaveBalance::class);

        $this->invalid('leave_type', fn () => $balance->reserve($employee, $type, 'Before eligibility', 1, '2027-02-01'));
        $balance->process($employee, $type, '2027-03-01');

        $credit = LeaveBalanceEntry::query()->sole();
        $this->assertSame('accrual', $credit->kind);
        $this->assertSame('2027-03-01', $credit->effective_on->toDateString());
        $this->assertSame(1, $credit->credit_units);
    }

    public function test_duration_excludes_weekends_and_company_holidays_and_requires_a_schedule(): void
    {
        $employee = Employee::factory()->create();
        EmployeeScheduleAssignment::factory()->for($employee)->for(WorkShift::factory())->create();
        HolidayCalendarEntry::factory()->create(['date' => '2027-01-11']);
        $duration = app(LeaveDuration::class);

        $this->assertSame(3, $duration->workingUnits($employee, '2027-01-08', '2027-01-12', ['2027-01-12']));
        $this->invalid('half_days', fn () => $duration->workingUnits($employee, '2027-01-08', '2027-01-12', ['2027-01-11']));
        $this->invalid('schedule', fn () => $duration->workingUnits($employee, '2026-12-31', '2027-01-01'));
    }

    public function test_explicit_policy_is_required_and_hourly_leave_is_rejected(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $url = route('hr.leave-types.store');
        $base = ['code' => ' TEST ', 'name' => 'Test policy', 'treatment' => 'paid', 'unit' => 'working_days', 'is_active' => true];
        $this->post($url, [...$base, 'unit' => 'hours', 'accrual_frequency' => 'none'])->assertSessionHasErrors([
            'unit' => 'Leave supports whole and half working days. Hourly leave is unavailable.',
        ]);
        $this->post($url, [...$base, 'accrual_frequency' => 'monthly', 'carryover_month' => 2])
            ->assertSessionHasErrors(['accrual_days', 'carryover_limit_days', 'carryover_expiry_days', 'policy_starts_on']);
        $this->assertDatabaseCount('leave_types', 0);
        $this->post($url, [...$base, 'accrual_frequency' => 'none'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas(LeaveType::class, ['code' => 'TEST', 'accrual_frequency' => 'none', 'accrual_units' => null]);
    }

    public function test_foreign_company_leave_records_are_hidden_and_cannot_be_posted(): void
    {
        $other = Company::query()->create(['name' => 'Other company']);
        $foreignEmployee = Employee::factory()->create(['company_id' => $other->id]);
        $foreignType = LeaveType::factory()->create(['company_id' => $other->id]);
        $localEmployee = Employee::factory()->create();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());

        $this->get(route('hr.leave-types.index'))->assertInertia(fn (AssertableInertia $page) => $page->has('types.data', 0));
        $this->get(route('hr.leave-types.show', $foreignType))->assertNotFound();
        $this->patch(route('hr.leave-types.update', $foreignType), [])->assertNotFound();
        $this->get(route('hr.employees.leave-balances.show', $foreignEmployee))->assertNotFound();
        $this->post(route('hr.employees.leave-balances.store', $localEmployee), $this->entryPayload($foreignType))->assertNotFound();
        $this->post(route('hr.employees.leave-balances.store', $foreignEmployee), $this->entryPayload($foreignType))->assertNotFound();
        $this->assertDatabaseCount('leave_balance_entries', 0);
    }

    /** @return array{int, int, int} */
    private function totals(Employee $employee, LeaveType $type): array
    {
        $totals = app(LeaveBalance::class)->totals($employee)->firstWhere('leave_type_id', $type->id);

        return [$totals?->credit_units ?? 0, $totals?->consumed_units ?? 0, $totals?->reserved_units ?? 0];
    }

    private function invalid(string $field, Closure $operation): void
    {
        try {
            $operation();
            $this->fail("Expected a validation error for {$field}.");
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function entryPayload(LeaveType $type, array $overrides = []): array
    {
        return [
            'leave_type' => $type->id, 'kind' => 'opening', 'days' => '1.5', 'effective_on' => '2027-01-01',
            'reason' => 'Verified opening balance', 'transaction' => Str::uuid()->toString(), ...$overrides,
        ];
    }
}
