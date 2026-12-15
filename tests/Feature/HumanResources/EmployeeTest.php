<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentClassification;
use App\Models\JobPosition;
use App\Models\PayrollGroup;
use App\Models\User;
use App\Models\Worksite;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_hr_creates_a_draft_without_an_account_and_audits_only_metadata(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());

        $this->post(route('hr.employees.store'), [
            'legal_name' => 'Mara Reyes',
            'work_email' => 'work@example.test',
            'bank_account' => 'private payload',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $employee = Employee::query()->sole();
        $this->assertSame('Mara Reyes', $employee->legal_name);
        $this->assertSame(Employee::DRAFT, $employee->status);
        $this->assertSame(Company::current()->id, $employee->company_id);
        $this->assertNull($employee->user_id);
        $this->assertNull($employee->hire_date);
        $this->assertMatchesRegularExpression('/^EMP-[A-Z0-9]{12}$/', $employee->employee_number);
        $this->assertDatabaseHas('activity_log', [
            'event' => 'hr.employee.created',
            'subject_type' => null,
            'subject_id' => null,
            'description' => 'Hr Employee Created',
            'properties' => null,
        ]);
    }

    public function test_a_competing_number_allocation_is_retried_and_the_number_cannot_be_edited(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        Employee::factory()->create(['employee_number' => 'EMP-COLLISION001']);

        $numbers = ['COLLISION001', 'REPLACEMENT2'];
        Str::createRandomStringsUsing(function (int $length) use (&$numbers): string {
            return $length === 12 && $numbers !== []
                ? array_shift($numbers)
                : substr(bin2hex(random_bytes($length)), 0, $length);
        });

        try {
            $this->post(route('hr.employees.store'), ['legal_name' => 'New employee'])
                ->assertRedirect()->assertSessionHasNoErrors();
        } finally {
            Str::createRandomStringsNormally();
        }

        $employee = Employee::query()->where('legal_name', 'New employee')->sole();
        $this->assertSame('EMP-REPLACEMENT2', $employee->employee_number);
        $this->patch(route('hr.employees.update', $employee), [
            'legal_name' => 'Changed name',
            'employee_number' => 'EMP-FORGED000000',
        ])->assertSessionHasErrors('employee_number');
        $this->patch(route('hr.employees.update', $employee), ['legal_name' => 'Changed name'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'employee_number' => 'EMP-REPLACEMENT2',
            'legal_name' => 'Changed name',
        ]);
    }

    public function test_an_existing_account_can_only_be_linked_once_per_company(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $account = User::factory()->create();
        $otherCompany = Company::create(['name' => 'Other company']);
        Employee::factory()->create(['company_id' => $otherCompany->id, 'user_id' => $account->id]);
        $second = Employee::factory()->create();

        $this->post(route('hr.employees.store'), ['legal_name' => 'Linked', 'user_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('hr.employees.store'), ['legal_name' => 'Duplicate', 'user_id' => $account->id])
            ->assertSessionHasErrors('user_id');
        $this->patch(route('hr.employees.update', $second), ['legal_name' => $second->legal_name, 'user_id' => $account->id])
            ->assertSessionHasErrors('user_id');

        $linked = Employee::query()->where('legal_name', 'Linked')->sole();
        $this->assertSame($account->id, $linked->user_id);
        $this->assertNull($second->refresh()->user_id);
        $this->assertDatabaseMissing('employees', ['legal_name' => 'Duplicate']);

        $this->patch(route('hr.employees.update', $linked), ['legal_name' => 'Linked', 'user_id' => null])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->patch(route('hr.employees.update', $second), ['legal_name' => $second->legal_name, 'user_id' => $account->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($account->id, $second->refresh()->user_id);
        $this->assertNull($linked->refresh()->user_id);
    }

    public function test_activation_requires_core_employment_fields_and_retains_assignments_when_inactivated(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $draft = Employee::factory()->create();
        $ready = Employee::factory()->readyForActivation()->create();

        $this->patch(route('hr.employees.activate', $draft))->assertSessionHasErrors([
            'worksite_id', 'department_id', 'job_position_id', 'employment_classification_id',
            'hire_date', 'pay_basis', 'payroll_group_id',
        ]);
        $this->assertSame(Employee::DRAFT, $draft->refresh()->status);

        $this->patch(route('hr.employees.activate', $ready))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(Employee::ACTIVE, $ready->refresh()->status);
        $this->patch(route('hr.employees.update', $ready), ['legal_name' => $ready->legal_name, 'payroll_group_id' => null])
            ->assertSessionHasErrors('payroll_group_id');
        $this->patch(route('hr.employees.deactivate', $ready))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('employees', [
            'id' => $ready->id,
            'employee_number' => $ready->employee_number,
            'status' => Employee::INACTIVE,
            'department_id' => $ready->department_id,
            'job_position_id' => $ready->job_position_id,
            'worksite_id' => $ready->worksite_id,
            'payroll_group_id' => $ready->payroll_group_id,
        ]);
    }

    public function test_activation_rejects_inactive_and_mismatched_assignments(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $position = JobPosition::factory()->create();
        $employee = Employee::factory()->readyForActivation()->create([
            'department_id' => Department::factory()->archived()->create()->id,
            'job_position_id' => $position->id,
            'worksite_id' => Worksite::factory()->inactive()->create()->id,
            'employment_classification_id' => EmploymentClassification::factory()->inactive()->create()->id,
        ]);

        $this->patch(route('hr.employees.activate', $employee))
            ->assertSessionHasErrors(['department_id', 'job_position_id', 'worksite_id', 'employment_classification_id']);

        $this->assertSame(Employee::DRAFT, $employee->refresh()->status);
    }

    public function test_activation_rejects_an_inactive_position_in_the_correct_department(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $position = JobPosition::factory()->inactive()->create();
        $employee = Employee::factory()->readyForActivation()->create([
            'department_id' => $position->department_id,
            'job_position_id' => $position->id,
        ]);

        $this->patch(route('hr.employees.activate', $employee))
            ->assertSessionHasErrors('job_position_id');

        $this->assertSame(Employee::DRAFT, $employee->refresh()->status);
    }

    /** @return array<string, array{string, class-string}> */
    public static function foreignReferences(): array
    {
        return [
            'department' => ['department_id', Department::class],
            'worksite' => ['worksite_id', Worksite::class],
            'position' => ['job_position_id', JobPosition::class],
            'classification' => ['employment_classification_id', EmploymentClassification::class],
            'payroll group' => ['payroll_group_id', PayrollGroup::class],
        ];
    }

    /** @param class-string<Department|Worksite|JobPosition|EmploymentClassification|PayrollGroup> $model */
    #[DataProvider('foreignReferences')]
    public function test_foreign_company_references_return_404(string $field, string $model): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $other = Company::create(['name' => 'Other company']);
        $foreign = $model::factory()->create(['company_id' => $other->id]);

        $this->post(route('hr.employees.store'), ['legal_name' => 'Wrong company', $field => $foreign->id])
            ->assertNotFound();

        $this->assertDatabaseMissing('employees', ['legal_name' => 'Wrong company']);
    }

    public function test_directory_filters_and_paginates_only_the_current_company(): void
    {
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());
        $department = Department::factory()->create();
        $worksite = Worksite::factory()->create();
        $matches = [
            'legal_name' => 'Team member',
            'display_name' => 'Operations',
            'status' => Employee::DRAFT,
            'department_id' => $department->id,
            'worksite_id' => $worksite->id,
        ];
        Employee::factory()->count(21)->create($matches);
        Employee::factory()->create([...$matches, 'status' => Employee::INACTIVE]);
        Employee::factory()->create([...$matches, 'worksite_id' => null]);
        Employee::factory()->create([...$matches, 'department_id' => null]);
        Employee::factory()->create([...$matches, 'display_name' => 'Other']);
        $other = Company::create(['name' => 'Other company']);
        $foreign = Employee::factory()->create([...$matches, 'company_id' => $other->id]);
        $foreignDepartment = Department::factory()->create(['company_id' => $other->id]);

        $query = ['search' => 'Operations', 'status' => 'draft', 'department_id' => $department->id, 'worksite_id' => $worksite->id];
        $this->get(route('hr.employees.index', $query))->assertInertia(
            fn (AssertableInertia $page) => $page->component('hr/employees')
                ->has('employees.data', 20)
                ->where('employees.total', 21)
                ->where('employees.current_page', 1),
        );
        $this->get(route('hr.employees.index', [...$query, 'page' => 2]))->assertInertia(
            fn (AssertableInertia $page) => $page->has('employees.data', 1)
                ->where('employees.current_page', 2)
                ->where('employees.data.0.display_name', 'Operations'),
        );

        $this->get(route('hr.employees.index', ['department_id' => $foreignDepartment->id]))->assertNotFound();
        $this->get(route('hr.employees.show', $foreign))->assertNotFound();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $this->get(route('hr.employees.edit', $foreign))->assertNotFound();
        $this->patch(route('hr.employees.update', $foreign), [])->assertNotFound();
        $this->patch(route('hr.employees.activate', $foreign))->assertNotFound();
        $this->patch(route('hr.employees.deactivate', $foreign))->assertNotFound();
    }

    public function test_basic_responses_use_a_field_allowlist_and_employee_permissions_do_not_manage_users(): void
    {
        $employee = Employee::factory()->active()->create(['user_id' => User::factory()->create()->id]);
        $directoryFields = [
            'id', 'employee_number', 'legal_name', 'display_name', 'work_email',
            'status', 'department', 'worksite', 'position',
        ];
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->get(route('hr.employees.index'))->assertInertia(function (AssertableInertia $page) use ($directoryFields): void {
            $row = $page->toArray()['props']['employees']['data'][0];
            $this->assertSame($directoryFields, array_keys($row));
        });
        $this->get(route('hr.employees.show', $employee))->assertInertia(function (AssertableInertia $page) use ($directoryFields): void {
            $page->component('hr/employee-profile');
            $profile = $page->toArray()['props']['record'];
            $this->assertSame([...$directoryFields, 'work_phone', 'hire_date', 'classification'], array_keys($profile));
        });
        $this->get(route('hr.employees.edit', $employee))->assertForbidden();
        $this->patch(route('hr.employees.deactivate', $employee))->assertForbidden();

        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $this->get(route('users.index'))->assertForbidden();
    }
}
