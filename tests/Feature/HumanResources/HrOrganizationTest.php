<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Department;
use App\Models\Item;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\Worksite;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class HrOrganizationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_hr_maintains_worksites_and_setup_reflects_active_current_company_records(): void
    {
        $this->withoutVite();
        $creator = User::factory()->withRole('hr_officer')->create();
        $editor = User::factory()->withRole('hr_officer')->create();
        $other = Company::create(['name' => 'Other company']);
        Worksite::factory()->create(['company_id' => $other->id, 'code' => 'HQ']);
        Worksite::factory()->inactive()->create();

        $payload = ['code' => ' hq ', 'name' => 'Main office', 'address' => 'First Street', 'timezone' => 'Asia/Manila'];
        $this->actingAs($creator)->post(route('hr.worksites.store'), $payload)
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.worksites.index');

        $worksite = Worksite::query()->where('company_id', Company::current()->id)->where('code', 'HQ')->sole();
        $this->assertSame($creator->id, $worksite->created_by);
        $this->assertSame($creator->id, $worksite->updated_by);

        $this->actingAs($editor)->patch(route('hr.worksites.update', $worksite), [
            ...$payload, 'name' => 'Main plant', 'address' => 'Second Street', 'timezone' => 'Asia/Taipei',
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('hr.worksites.index');

        $this->assertDatabaseHas('worksites', [
            'id' => $worksite->id, 'name' => 'Main plant', 'address' => 'Second Street',
            'timezone' => 'Asia/Taipei', 'created_by' => $creator->id, 'updated_by' => $editor->id,
        ]);
        $this->get(route('hr.setup'))->assertInertia(fn (AssertableInertia $page) => $page->where('activeWorksites', 1));

        $this->patch(route('hr.worksites.deactivate', $worksite))->assertRedirectToRoute('hr.worksites.index');
        $this->assertFalse($worksite->refresh()->is_active);
        $this->get(route('hr.setup'))->assertInertia(fn (AssertableInertia $page) => $page->where('activeWorksites', 0));
        $this->get(route('hr.worksites.index', ['search' => 'HQ', 'status' => 'inactive']))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('hr/organization')
                ->where('records.total', 1)->where('records.data.0.id', $worksite->id)
                ->where('records.data.0.status', 'inactive')->missing('records.data.0.created_by'));
        $this->get(route('hr.worksites.index', ['status' => 'active']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('records.total', 0));
    }

    // Since Departments 1–2 (#17), Purchasing no longer edits department records: HR does, and Purchasing
    // keeps only the routing fields (head, deputy, cost centre, members) under settings.departments.manage.
    public function test_hr_and_purchasing_maintain_the_same_departments_with_independent_permissions(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();
        $officer = User::factory()->withRole('hr_officer')->create();

        $this->actingAs($admin)->post(route('hr.departments.store'), ['code' => 'OPS', 'name' => 'Operations'])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.departments.index');
        $department = Department::query()->where('code', 'OPS')->sole();

        $this->actingAs($officer)->get(route('hr.departments.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('records.data.0.id', $department->id));
        $this->get(route('purchasing.settings.edit'))->assertForbidden();
        // The purchasing-side editor is Settings > Department heads & routing (settings.departments.manage).
        $this->put(route('settings.departments.update', $department), ['cost_centre_code' => 'CC-1'])->assertForbidden();

        $this->post(route('hr.departments.store'), ['code' => ' FIN ', 'name' => 'Finance'])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.departments.index');
        $this->assertDatabaseHas('departments', [
            'code' => 'FIN', 'company_id' => Company::current()->id, 'created_by' => $officer->id, 'updated_by' => $officer->id,
        ]);
        $this->patch(route('hr.departments.update', $department), ['code' => 'OPS', 'name' => 'Plant Operations', 'status' => 'active'])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('hr.departments.index');
        $this->assertSame($admin->id, $department->refresh()->created_by);
        $this->assertSame($officer->id, $department->updated_by);

        $this->patch(route('hr.departments.deactivate', $department))->assertRedirectToRoute('hr.departments.index');
        $this->assertSame(RecordStatus::Archived, $department->refresh()->status);
        $this->get(route('hr.setup'))->assertInertia(fn (AssertableInertia $page) => $page->where('activeDepartments', 1));
        $this->actingAs($admin)->get(route('purchasing.settings.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('departments.1', $department->toOption()));
    }

    public function test_hr_setup_mutations_validate_codes_fields_and_company_scope(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $other = Company::create(['name' => 'Other company']);
        $worksite = Worksite::factory()->create(['code' => 'HQ']);
        $department = Department::factory()->create(['code' => 'OPS']);
        $foreignWorksite = Worksite::factory()->create(['company_id' => $other->id]);
        $foreignDepartment = Department::factory()->create(['company_id' => $other->id]);

        $this->post(route('hr.worksites.store'), ['code' => ' hq ', 'name' => 'Office', 'address' => 'First Street', 'timezone' => 'Local', 'company_id' => $other->id, 'created_by' => 0])
            ->assertSessionHasErrors(['code', 'timezone', 'company_id', 'created_by']);
        $this->post(route('hr.departments.store'), ['code' => ' ops ', 'name' => 'Operations', 'company_id' => $other->id, 'updated_by' => 0])
            ->assertSessionHasErrors(['code', 'company_id', 'updated_by']);

        $this->patch(route('hr.worksites.update', $worksite), ['company_id' => 'invalid'])->assertSessionHasErrors('company_id');
        $this->patch(route('hr.departments.update', $department), ['company_id' => 'invalid'])->assertSessionHasErrors('company_id');

        $this->patch(route('hr.worksites.update', $foreignWorksite), [])->assertNotFound();
        $this->patch(route('hr.worksites.deactivate', $foreignWorksite))->assertNotFound();
        $this->patch(route('hr.departments.update', $foreignDepartment), [])->assertNotFound();
        $this->patch(route('hr.departments.deactivate', $foreignDepartment))->assertNotFound();
        $this->get(route('hr.departments.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('records.total', 1));

        $this->actingAs(User::factory()->withRole('viewer')->create());
        $this->get(route('hr.worksites.index'))->assertForbidden();
        $this->patch(route('hr.departments.deactivate', $department))->assertForbidden();
    }

    public function test_an_archived_department_remains_on_an_existing_approval_band_only(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $department = Department::factory()->create();
        $url = route('purchasing.approval-rules.update');
        $band = [
            'department_id' => $department->id, 'min_amount' => '0', 'max_amount' => '100',
            'approvers' => [['type' => 'role', 'role_id' => Role::forKey('admin')->id]],
        ];
        $payload = ['document_type' => 'purchase_order', 'bands' => [$band]];

        $this->put($url, $payload)->assertSessionHasNoErrors();
        $this->patch(route('hr.departments.deactivate', $department))->assertRedirectToRoute('hr.departments.index');
        $this->put($url, $payload)->assertSessionHasNoErrors();
        $this->put($url, ['document_type' => 'purchase_order', 'bands' => [
            $band, [...$band, 'min_amount' => '101', 'max_amount' => null],
        ]])->assertSessionHasErrors('bands.1.department_id');
    }

    public function test_archived_departments_are_unavailable_for_new_purchase_request_assignments(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->admin()->create());
        $department = Department::factory()->create();
        $active = Department::factory()->create();
        $item = Item::factory()->create(['is_purchasable' => true]);
        $payload = ['department_id' => $department->id, 'lines' => [['item_id' => $item->id, 'uom_id' => $item->base_uom_id, 'qty' => 1]]];

        $this->post(route('purchasing.requests.store'), $payload)->assertSessionHasNoErrors();
        $request = PurchaseRequest::query()->sole();
        $this->patch(route('hr.departments.deactivate', $department))->assertRedirectToRoute('hr.departments.index');

        $this->get(route('purchasing.requests.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('options.departments', 1)
                ->where('options.departments.0.id', $active->id));
        $this->post(route('purchasing.requests.store'), $payload)->assertSessionHasErrors('department_id');
        $this->put(route('purchasing.requests.update', $request), $payload)->assertSessionHasNoErrors();
        $this->assertSame($department->id, $request->refresh()->department_id);
    }
}
