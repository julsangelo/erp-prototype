<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Department;
use App\Models\JobPosition;
use App\Models\User;
use App\Support\PositionAssignment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class JobPositionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_hr_can_create_edit_filter_and_deactivate_a_departmental_position(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $department = Department::factory()->create();
        $otherDepartment = Department::factory()->create();
        $archived = Department::factory()->archived()->create();
        JobPosition::factory()->create(['department_id' => $otherDepartment->id, 'title' => 'Operator']);
        $payload = ['code' => ' opr-1 ', 'title' => 'Operator', 'department_id' => $department->id];

        $this->post(route('hr.positions.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.positions.index');
        $position = JobPosition::query()->where('code', 'OPR-1')->sole();
        $this->assertTrue($position->department->is($department));
        $this->assertSame(Company::current()->id, $position->company_id);
        $this->assertTrue($position->is_active);

        $update = ['title' => 'Press Operator', 'department_id' => $department->id, 'description' => 'Operates the press.'];
        $this->patch(route('hr.positions.update', $position), [...$update, 'code' => 'OTHER'])
            ->assertSessionHasErrors('code');
        $this->patch(route('hr.positions.update', $position), $update)
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.positions.index');
        $this->patch(route('hr.positions.deactivate', $position))->assertRedirectToRoute('hr.positions.index');
        $this->assertDatabaseHas('job_positions', [
            'id' => $position->id, 'code' => 'OPR-1', 'department_id' => $department->id, 'is_active' => false,
        ]);

        $this->get(route('hr.positions.index', ['search' => 'press', 'department_id' => $department->id, 'status' => 'inactive']))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('hr/positions')
                ->where('positions.total', 1)
                ->where('positions.data.0.title', 'Press Operator')
                ->where('positions.data.0.department.id', $department->id)
                ->where('positions.data.0.description', 'Operates the press.')
                ->where('positions.data.0.is_active', false)
                ->missing('positions.data.0.employees_count')
                ->where('departments', fn ($options): bool => collect($options)->pluck('id')->contains($archived->id))
                ->where('activeDepartments', fn ($options): bool => ! collect($options)->pluck('id')->contains($archived->id)));
    }

    public function test_codes_are_unique_per_company_and_foreign_records_are_hidden(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $department = Department::factory()->create();
        $other = Company::create(['name' => 'Other company']);
        $foreignDepartment = Department::factory()->create(['company_id' => $other->id]);
        $foreignPosition = JobPosition::factory()->create([
            'code' => 'OPR-1', 'company_id' => $other->id, 'department_id' => $foreignDepartment->id,
        ]);
        $payload = ['code' => 'OPR-1', 'title' => 'Operator', 'department_id' => $department->id];

        $this->post(route('hr.positions.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('hr.positions.store'), [...$payload, 'code' => ' opr-1 '])->assertSessionHasErrors('code');
        $this->post(route('hr.positions.store'), [...$payload, 'code' => 'OPR-2', 'department_id' => $foreignDepartment->id])->assertNotFound();
        $this->patch(route('hr.positions.update', $foreignPosition), [])->assertNotFound();
        $this->patch(route('hr.positions.deactivate', $foreignPosition))->assertNotFound();
        $this->get(route('hr.positions.index', ['department_id' => $foreignDepartment->id]))->assertNotFound();
        $this->get(route('hr.positions.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('positions.total', 1)->has('departments', 1));
    }

    public function test_creation_requires_a_valid_active_department(): void
    {
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $archived = Department::factory()->archived()->create();
        $payload = ['code' => 'OPR', 'title' => 'Operator'];

        $this->post(route('hr.positions.store'), $payload)->assertSessionHasErrors('department_id');
        $this->post(route('hr.positions.store'), [...$payload, 'department_id' => $archived->id + 1])->assertSessionHasErrors('department_id');
        $this->post(route('hr.positions.store'), [...$payload, 'department_id' => $archived->id])->assertSessionHasErrors('department_id');
        $this->assertDatabaseCount('job_positions', 0);
    }

    public function test_an_activation_position_must_be_assignable_to_the_active_department(): void
    {
        $department = Department::factory()->create();
        $position = JobPosition::factory()->create(['department_id' => $department->id]);
        JobPosition::factory()->inactive()->create(['department_id' => $department->id]);
        JobPosition::factory()->create();
        $validator = app(PositionAssignment::class);

        $this->assertTrue($validator->requireForActivation($position->id, $department->id)->is($position));
        $this->assertSame([$position->id], JobPosition::query()->assignableTo(Company::current(), $department->id)->pluck('id')->all());
    }

    public function test_activation_returns_not_found_for_a_foreign_position(): void
    {
        $department = Department::factory()->create();
        $otherCompany = Company::create(['name' => 'Other company']);
        $foreign = JobPosition::factory()->create(['company_id' => $otherCompany->id]);

        $this->expectException(NotFoundHttpException::class);

        app(PositionAssignment::class)->requireForActivation($foreign->id, $department->id);
    }

    /** @return array<string, array{string}> */
    public static function invalidAssignments(): array
    {
        return [
            'missing' => ['missing'],
            'inactive position' => ['inactive'],
            'different department' => ['mismatch'],
            'archived department' => ['archived'],
        ];
    }

    #[DataProvider('invalidAssignments')]
    public function test_activation_rejects_invalid_position_assignments(string $scenario): void
    {
        $department = $scenario === 'archived' ? Department::factory()->archived()->create() : Department::factory()->create();
        $position = JobPosition::factory()->create(['department_id' => $department->id, 'is_active' => $scenario !== 'inactive']);
        $departmentId = $scenario === 'mismatch' ? Department::factory()->create()->id : $department->id;

        $this->expectException(ValidationException::class);

        app(PositionAssignment::class)->requireForActivation($scenario === 'missing' ? null : $position->id, $departmentId);
    }
}
