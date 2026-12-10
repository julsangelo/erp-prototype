<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeCompensation;
use App\Models\EmploymentAssignment;
use App\Models\JobPosition;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\RecordStatus;
use App\Support\EmploymentHistory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmploymentHistoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_assignment_rejects_self_reporting_and_a_cycle_that_would_begin_later(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $first = Employee::factory()->create();
        $second = Employee::factory()->create();
        $third = Employee::factory()->create();
        EmploymentAssignment::factory()->for($second)->reportingTo($third)->create(['effective_from' => '2027-01-05']);
        EmploymentAssignment::factory()->for($third)->reportingTo($first)->create(['effective_from' => '2027-02-01']);

        $this->post(route('hr.employees.assignments.store', $first), $this->assignment('2027-01-01', ['manager_id' => $first->id]))
            ->assertSessionHasErrors(['manager_id' => 'An employee cannot report to themselves.']);
        $this->post(route('hr.employees.assignments.store', $first), $this->assignment('2027-01-01', ['manager_id' => $second->id]))
            ->assertSessionHasErrors(['manager_id' => 'This reporting line would create a cycle.']);

        EmploymentAssignment::factory()->for($first)->create(['effective_from' => '2027-02-01', 'manager_id' => null]);
        $this->post(route('hr.employees.assignments.store', $first), $this->assignment('2027-01-01', ['manager_id' => $second->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('employment_assignments', [
            'employee_id' => $first->id,
            'manager_id' => $second->id,
            'effective_from' => '2027-01-01',
        ]);
    }

    public function test_foreign_manager_and_organization_ids_are_not_found_and_positions_must_match_departments(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $employee = Employee::factory()->create();
        $foreign = Company::create(['name' => 'Other company']);
        $foreignManager = Employee::factory()->create(['company_id' => $foreign->id]);
        $foreignDepartment = Department::factory()->create(['company_id' => $foreign->id]);
        $department = Department::factory()->create();
        $otherPosition = JobPosition::factory()->create();
        $url = route('hr.employees.assignments.store', $employee);

        $this->post($url, $this->assignment('2027-01-01', ['manager_id' => $foreignManager->id]))->assertNotFound();
        $this->post($url, $this->assignment('2027-01-01', ['department_id' => $foreignDepartment->id]))->assertNotFound();
        $this->post($url, $this->assignment('2027-01-01', [
            'department_id' => $department->id,
            'job_position_id' => $otherPosition->id,
        ]))->assertSessionHasErrors(['job_position_id' => 'Select a position in the assigned department.']);
        $active = Employee::factory()->active()->create();
        $this->patch(route('hr.employees.update', $active), [
            'legal_name' => $active->legal_name,
            'department_id' => $foreignDepartment->id,
        ])->assertNotFound();
        $this->assertDatabaseCount('employment_assignments', 0);
    }

    public function test_direct_report_scope_uses_todays_manager_and_excludes_descendants_and_department_peers(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 15)->startOfDay());
        $actor = User::factory()->withRole('department_head')->create();
        $manager = Employee::factory()->active()->create(['user_id' => $actor->id, 'legal_name' => 'Casey Manager']);
        $report = Employee::factory()->create(['legal_name' => 'Drew Report']);
        $descendant = Employee::factory()->create();
        $peer = Employee::factory()->create(['department_id' => $manager->department_id]);
        $former = Employee::factory()->create();
        $future = Employee::factory()->create();
        $foreignEmployee = Employee::factory()->create(['company_id' => Company::create(['name' => 'Foreign team'])->id]);

        EmploymentAssignment::factory()->for($report)->reportingTo($manager)->create();
        EmploymentAssignment::factory()->for($descendant)->reportingTo($report)->create();
        EmploymentAssignment::factory()->for($former)->reportingTo($manager)->create();
        EmploymentAssignment::factory()->for($former)->create(['effective_from' => '2027-01-15']);
        EmploymentAssignment::factory()->for($future)->reportingTo($manager)->create(['effective_from' => '2027-01-16']);
        EmploymentAssignment::factory()->for($foreignEmployee)->reportingTo($manager)->create();

        $this->actingAs($actor)
            ->get(route('hr.my-team.index', ['as_of' => '2027-01-16']))
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('hr/reporting-lines')
                ->where('asOf', '2027-01-15')
                ->has('employees', 2)
                ->where('employees.0.id', $manager->id)
                ->where('employees.1.id', $report->id));
        $this->get(route('hr.employees.show', $manager))->assertOk();
        $this->get(route('hr.employees.show', $report))->assertInertia(
            fn (AssertableInertia $page) => $page->where('manager', 'Casey Manager')->where('assignments', null),
        );
        foreach ([$descendant, $peer, $former, $future, $foreignEmployee] as $hidden) {
            $this->get(route('hr.employees.show', [$hidden, 'as_of' => '2027-01-14']))->assertNotFound();
        }
        $this->get(route('hr.reporting-lines.index'))->assertForbidden();
        $this->get(route('hr.employees.compensation.show', $report))->assertForbidden();

        $manager->forceFill(['user_id' => null])->save();
        $this->get(route('hr.my-team.index'))->assertNotFound();
        $this->get(route('hr.employees.show', $report))->assertNotFound();

        $manager->forceFill(['user_id' => $actor->id, 'status' => Employee::INACTIVE])->save();
        $this->get(route('hr.my-team.index'))->assertNotFound();
        $this->get(route('hr.employees.show', $report))->assertNotFound();
    }

    public function test_backdated_assignment_preserves_existing_records_and_resolves_the_next_boundary(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 15)->startOfDay());
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $manager = Employee::factory()->active()->create(['legal_name' => 'Original manager']);
        $legacy = Department::factory()->create(['name' => 'Legacy department']);
        $dated = Department::factory()->create(['name' => 'Dated department']);
        $position = JobPosition::factory()->create(['department_id' => $dated->id, 'title' => 'Original position']);
        $employee = Employee::factory()->create(['department_id' => $legacy->id]);
        $url = route('hr.employees.assignments.store', $employee);

        $this->post($url, $this->assignment('2027-02-01', ['department_id' => $legacy->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $payload = $this->assignment('2027-01-15', [
            'department_id' => $dated->id,
            'job_position_id' => $position->id,
            'manager_id' => $manager->id,
        ]);
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertSessionHasErrors('effective_from');

        $dated->forceFill(['status' => RecordStatus::Archived])->save();
        $position->forceFill(['is_active' => false])->save();
        $manager->forceFill(['status' => Employee::INACTIVE])->save();

        $this->get(route('hr.employees.show', [$employee, 'as_of' => '2027-01-14']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('record.department', 'Legacy department'));
        $this->get(route('hr.employees.show', [$employee, 'as_of' => '2027-01-15']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('record.department', 'Dated department')
                ->where('record.position', 'Original position')->where('manager', 'Original manager')->has('assignments', 2));
        $this->get(route('hr.employees.show', [$employee, 'as_of' => '2027-02-01']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('record.department', 'Legacy department')->where('manager', null));
        $this->get(route('hr.employees.index', ['department_id' => $dated->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('employees.data', 1)->where('employees.data.0.id', $employee->id));

        $this->assertSame($legacy->id, $employee->fresh()->department_id);
        $this->assertDatabaseCount('employee_compensations', 0);
    }

    public function test_backdated_compensation_is_exact_and_surfaces_only_intersecting_payroll_periods(): void
    {
        $group = PayrollGroup::factory()->create(['name' => 'Monthly']);
        $employee = Employee::factory()->create(['payroll_group_id' => $group->id]);
        $first = PayrollPeriod::factory()->create(['payroll_group_id' => $group->id]);
        PayrollPeriod::factory()->create([
            'payroll_group_id' => $group->id,
            'cutoff_start' => '2027-01-16',
            'cutoff_end' => '2027-01-31',
            'pay_date' => '2027-02-05',
        ]);
        $later = EmployeeCompensation::factory()->for($employee)->create(['effective_from' => '2027-01-16']);
        $actor = User::factory()->withRole('payroll_officer')->create();
        $this->actingAs($actor);
        $url = route('hr.employees.compensation.store', $employee);
        $payload = $this->compensation('2027-01-15', '99999999999999.9999');

        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas("compensation_affected_periods.{$employee->id}", [[
                'id' => $first->id,
                'group' => 'Monthly',
                'start' => '2027-01-01',
                'end' => '2027-01-15',
            ]]);
        $this->post($url, $payload)->assertSessionHasErrors('effective_from')->assertSessionMissing('_old_input');
        $new = $employee->compensations()->whereDate('effective_from', '2027-01-15')->sole();
        $this->assertSame('99999999999999.9999', $new->basicRate());
        $this->assertSame($actor->id, (int) $new->created_by);
        $this->assertSame('32000.0000', $later->fresh()->basicRate());
        $this->assertDatabaseHas('activity_log', ['event' => 'hr.payroll.compensation.recorded', 'properties' => null]);
        $periodHistory = app(EmploymentHistory::class)->forPayrollPeriod($employee, $first);
        $this->assertSame([
            ['2027-01-01', '2027-01-14', null, $group->id],
            ['2027-01-15', '2027-01-15', $new->id, $group->id],
        ], array_map(fn (array $segment): array => [
            $segment['start'], $segment['end'], $segment['compensation']?->id, $segment['assignment']['payroll_group_id'],
        ], $periodHistory));

        $this->get(route('hr.employees.compensation.show', [$employee, 'as_of' => '2027-01-14']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('currentId', null));
        $this->get(route('hr.employees.compensation.show', [$employee, 'as_of' => '2027-01-15']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('currentId', $new->id)
                ->where('history.1.basic_rate', '99999999999999.9999')->where('history.1.currency', 'PHP'));
        $this->get(route('hr.employees.compensation.show', [$employee, 'as_of' => '2027-01-16']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('currentId', $later->id)->has('history', 2));
    }

    public function test_a_backdated_assignment_uses_the_selected_dates_baseline_and_rejects_a_stale_form(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $legacyDepartment = Department::factory()->create();
        $earlierDepartment = Department::factory()->create();
        $laterDepartment = Department::factory()->create();
        $employee = Employee::factory()->create(['department_id' => $legacyDepartment->id]);
        EmploymentAssignment::factory()->for($employee)->create([
            'effective_from' => '2027-02-01', 'department_id' => $laterDepartment->id,
        ]);
        $page = $this->get(route('hr.employees.assignments.create', [$employee, 'as_of' => '2027-01-15']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('asOf', '2027-01-15')
                ->where('current.department_id', $legacyDepartment->id));
        $version = $page->viewData('page')['props']['assignmentVersion'];

        $store = route('hr.employees.assignments.store', $employee);
        $this->post($store, $this->assignment('2027-01-10', ['department_id' => $earlierDepartment->id]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post($store, [
            ...$this->assignment('2027-01-15', ['department_id' => $legacyDepartment->id]),
            'assignment_version' => $version,
        ])->assertSessionHasErrors(['effective_from' => 'The assignment for this date has changed. Reload the date before saving.']);

        $this->assertDatabaseMissing('employment_assignments', ['employee_id' => $employee->id, 'effective_from' => '2027-01-15']);
    }

    public function test_backdated_group_changes_surface_both_calendars_and_resolve_only_days_in_the_requested_group(): void
    {
        $original = PayrollGroup::factory()->create(['name' => 'Original group']);
        $temporary = PayrollGroup::factory()->create(['name' => 'Temporary group']);
        $employee = Employee::factory()->create(['payroll_group_id' => $original->id]);
        $originalPeriod = PayrollPeriod::factory()->create(['payroll_group_id' => $original->id]);
        $temporaryPeriod = PayrollPeriod::factory()->create(['payroll_group_id' => $temporary->id]);
        $nextPeriod = PayrollPeriod::factory()->create([
            'payroll_group_id' => $original->id, 'cutoff_start' => '2027-01-16',
            'cutoff_end' => '2027-01-31', 'pay_date' => '2027-02-05',
        ]);
        $scheduled = EmploymentAssignment::factory()->for($employee)->create([
            'effective_from' => '2027-01-16', 'payroll_group_id' => $original->id,
        ]);
        EmployeeCompensation::factory()->for($employee)->create(['effective_from' => '2027-01-16']);

        $this->actingAs(User::factory()->withRole('hr_officer')->create())
            ->post(route('hr.employees.assignments.store', $employee), $this->assignment('2027-01-10', ['payroll_group_id' => $temporary->id]))
            ->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas("employment_affected_periods.{$employee->id}", fn (array $periods): bool => array_column($periods, 'id') === [$originalPeriod->id, $temporaryPeriod->id]);

        $this->actingAs(User::factory()->withRole('payroll_officer')->create())
            ->post(route('hr.employees.compensation.store', $employee), $this->compensation('2027-01-05', '1000.01'))
            ->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas("compensation_affected_periods.{$employee->id}", fn (array $periods): bool => array_column($periods, 'id') === [$originalPeriod->id, $temporaryPeriod->id]);

        $resolver = app(EmploymentHistory::class);
        $temporarySegments = $resolver->forPayrollPeriod($employee, $temporaryPeriod);
        $this->assertCount(1, $temporarySegments);
        $this->assertSame('2027-01-10', $temporarySegments[0]['start']);
        $this->assertSame('2027-01-15', $temporarySegments[0]['end']);
        $this->assertSame('1000.0100', $temporarySegments[0]['compensation']->basicRate());
        $this->assertSame('2027-01-09', $resolver->forPayrollPeriod($employee, $originalPeriod)[1]['end']);
        $this->assertSame($scheduled->id, $resolver->forPayrollPeriod($employee, $nextPeriod)[0]['assignment_id']);
    }

    public function test_compensation_read_and_write_are_independent_and_do_not_require_employee_view(): void
    {
        $employee = Employee::factory()->create();
        EmployeeCompensation::factory()->for($employee)->create(['change_reason' => 'Restricted reason']);
        $show = route('hr.employees.compensation.show', $employee);
        $store = route('hr.employees.compensation.store', $employee);

        $this->actingAs(User::factory()->withRole('hr_officer')->create())
            ->get(route('hr.employees.show', $employee))
            ->assertOk()->assertDontSee('Restricted reason')->assertDontSee('32000.0000');
        $this->get($show)->assertForbidden();
        $this->post($store, $this->compensation('2027-02-01', '1.01'))->assertForbidden();

        $this->actingAs($this->withCompensationGrant('hr.payroll.compensation.manage'));
        $this->get($show)->assertInertia(fn (AssertableInertia $page) => $page->missing('history')->missing('currentId'));
        $this->post($store, $this->compensation('2027-02-01', '1.01'))->assertRedirect()->assertSessionHasNoErrors();
        $this->get($show)->assertDontSee('Restricted reason');

        $this->actingAs($this->withCompensationGrant('hr.payroll.compensation.view'));
        $this->get(route('hr.employees.show', $employee))->assertForbidden();
        $this->get(route('hr.compensation.index'))->assertOk();
        $this->get($show)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('history.1.change_reason', 'Restricted reason')->where('history.0.basic_rate', '1.0100'));
        $this->post($store, $this->compensation('2027-03-01', '2.02'))->assertForbidden();
    }

    /** @return array<string, array{mixed, string}> */
    public static function invalidRates(): array
    {
        return [
            'negative' => ['-1.0000', 'basic_rate'],
            'excess scale' => ['1.00001', 'basic_rate'],
            'exponent' => ['1e3', 'basic_rate'],
            'json number' => [10.005, 'basic_rate'],
            'overflow' => ['100000000000000.0000', 'basic_rate'],
        ];
    }

    #[DataProvider('invalidRates')]
    public function test_compensation_rejects_unsupported_decimal_inputs(mixed $rate, string $field): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $employee = Employee::factory()->create();
        $this->postJson(route('hr.employees.compensation.store', $employee), $this->compensation('2027-01-01', $rate))
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('employee_compensations', 0);
    }

    /** @param array<string, int|null> $overrides
     * @return array<string, string|int|null>
     */
    private function assignment(string $date, array $overrides = []): array
    {
        return [
            'effective_from' => $date,
            'department_id' => null,
            'job_position_id' => null,
            'worksite_id' => null,
            'employment_classification_id' => null,
            'payroll_group_id' => null,
            'manager_id' => null,
            ...$overrides,
        ];
    }

    /** @return array<string, mixed> */
    private function compensation(string $date, mixed $rate): array
    {
        return [
            'effective_from' => $date,
            'basic_rate' => $rate,
            'pay_basis' => 'monthly',
            'change_reason' => 'Compensation review',
        ];
    }

    private function withCompensationGrant(string $key): User
    {
        $role = Role::create(['key' => str_replace('.', '_', $key), 'name' => $key, 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->where('key', $key)->sole()->id);

        return User::factory()->create(['role_id' => $role->id]);
    }
}
