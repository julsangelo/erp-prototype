<?php

namespace Tests\Feature\Settings;

use App\Auth\PermissionCatalogue;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\UserStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Departments 1: Settings > Department heads & routing (head, deputy, cost centre and assigned users) for
 * the departments HR maintains.
 */
class DepartmentSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_key_is_in_the_catalogue_for_administrators(): void
    {
        $this->assertSame(['label' => 'Manage department heads & routing', 'group' => 'administration'], PermissionCatalogue::permissions()['settings.departments.manage']);
        $this->assertContains('settings.departments.manage', PermissionCatalogue::roles()['admin']['permissions']);
        $this->assertTrue(User::factory()->admin()->create()->hasPermission('settings.departments.manage'));
        $this->assertFalse(User::factory()->withRole('department_head')->create()->hasPermission('settings.departments.manage'));
    }

    public function test_roles_that_managed_purchasing_settings_keep_managing_departments(): void
    {
        $custom = Role::query()->create(['key' => 'purchasing_lead', 'name' => 'Purchasing lead', 'description' => 'Custom', 'is_system' => false]);
        $custom->permissions()->attach(Permission::query()->where('key', 'purchasing.settings.manage')->value('id'));
        $other = Role::query()->create(['key' => 'clerk_plus', 'name' => 'Clerk plus', 'description' => 'Custom', 'is_system' => false]);

        $migration = require database_path('migrations/2026_12_15_100003_grant_settings_departments_manage.php');
        $migration->up();

        $has = fn (Role $role): bool => DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permission_role.role_id', $role->id)
            ->where('permissions.key', 'settings.departments.manage')
            ->exists();
        $this->assertTrue($has($custom));
        $this->assertFalse($has($other));
        $this->assertTrue($has(Role::forKey('admin')));
    }

    public function test_the_page_lists_departments_with_heads_members_and_candidates(): void
    {
        $this->withoutVite();
        $head = User::factory()->withRole('department_head')->create(['name' => 'M. Reyes']);
        $production = Department::factory()->create(['code' => 'PROD', 'name' => 'Production', 'head_user_id' => $head->id, 'cost_centre_code' => 'CC-100']);
        User::factory()->withRole('warehouse_clerk')->create(['name' => 'A. Dela Cruz', 'department_id' => $production->id]);
        User::factory()->withRole('buyer')->create(['name' => 'Z. Inactive', 'status' => UserStatus::Inactive]);

        $this->actingAs(User::factory()->admin()->create(['name' => 'Admin']))
            ->get(route('settings.departments.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/departments')
                ->has('departments', 1)
                ->where('departments.0.code', 'PROD')
                ->where('departments.0.head', ['id' => $head->id, 'name' => 'M. Reyes'])
                ->where('departments.0.deputy', null)
                ->where('departments.0.cost_centre_code', 'CC-100')
                ->where('departments.0.members.0.name', 'A. Dela Cruz')
                // Head and deputy candidates hold an approve permission; the clerk does not.
                ->where('approvers', fn ($approvers): bool => collect($approvers)->pluck('name')->sort()->values()->all() === ['Admin', 'M. Reyes'])
                ->where('users', fn ($users): bool => ! collect($users)->contains('name', 'Z. Inactive')
                    && collect($users)->firstWhere('name', 'A. Dela Cruz')['department_code'] === 'PROD'));
    }

    public function test_users_without_the_key_are_refused(): void
    {
        $this->withoutVite();
        $department = Department::factory()->create();

        foreach (['buyer', 'department_head', 'ops_head', 'finance', 'inventory_manager', 'viewer', 'hr_officer'] as $role) {
            $user = User::factory()->withRole($role)->create();

            $this->actingAs($user)->get(route('settings.departments.index'))->assertForbidden();
            $this->actingAs($user)->put(route('settings.departments.update', $department), ['cost_centre_code' => 'X'])->assertForbidden();
        }

        $this->assertNull($department->fresh()?->cost_centre_code);
    }

    public function test_hr_owns_the_records_so_there_is_no_create_and_no_code_name_or_status_edit(): void
    {
        $this->assertFalse(Route::has('settings.departments.store'));
        $this->assertFalse(Route::has('purchasing.departments.store'));
        $this->assertFalse(Route::has('purchasing.departments.update'));

        $this->actingAs(User::factory()->admin()->create());
        $production = Department::factory()->create(['code' => 'PROD', 'name' => 'Production']);
        $message = 'Department code, name and status are maintained in HR > Departments.';

        $this->put(route('settings.departments.update', $production), ['code' => 'NEW', 'name' => 'Renamed', 'status' => 'archived'])
            ->assertSessionHasErrors(['code' => $message, 'name' => $message, 'status' => $message]);
        $this->assertSame(['PROD', 'Production', 'active'], [$production->fresh()?->code, $production->fresh()?->name, $production->fresh()?->status->value]);
    }

    public function test_the_routing_of_a_department_is_saved_and_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $production = Department::factory()->create(['code' => 'PROD', 'name' => 'Production']);
        $head = User::factory()->withRole('department_head')->create();
        $deputy = User::factory()->withRole('ops_head')->create();
        $clerk = User::factory()->withRole('warehouse_clerk')->create();

        $this->actingAs($admin)
            ->put(route('settings.departments.update', $production), [
                'head_user_id' => $head->id,
                'deputy_user_id' => $deputy->id,
                'cost_centre_code' => ' cc-100 ',
                'user_ids' => [$clerk->id, $head->id],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('settings.departments.index');

        $department = $production->fresh();
        $this->assertSame($head->id, $department?->head_user_id);
        $this->assertSame($deputy->id, $department?->deputy_user_id);
        $this->assertSame('CC-100', $department?->cost_centre_code);
        $this->assertSame($admin->id, $department?->updated_by);
        $this->assertSame($production->id, $clerk->fresh()?->department_id);
        $this->assertSame($production->id, $head->fresh()?->department_id);
        // The deputy was left out of the list but always belongs to the department.
        $this->assertSame($production->id, $deputy->fresh()?->department_id);

        $log = ActivityLog::query()->where('event', 'department.routing_updated')->sole();
        $this->assertNull($log->properties['before']['head_user_id'] ?? null);
        $this->assertSame($head->id, $log->properties['after']['head_user_id'] ?? null);
    }

    public function test_an_inactive_department_is_listed_but_not_editable(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->admin()->create());
        $archived = Department::factory()->archived()->create(['code' => 'OLD']);

        $this->get(route('settings.departments.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('departments.0.status', 'archived')->where('canViewHrDepartments', true));
        $this->put(route('settings.departments.update', $archived), ['cost_centre_code' => 'CC-1'])
            ->assertSessionHasErrors(['department' => 'OLD is inactive. Reactivate it in HR > Departments before changing its routing.']);
        $this->assertNull($archived->fresh()?->cost_centre_code);
    }

    public function test_a_head_or_deputy_must_be_an_active_user_who_can_approve_requests_or_orders(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $production = Department::factory()->create(['code' => 'PROD']);
        $clerk = User::factory()->withRole('warehouse_clerk')->create(['name' => 'M. Reyes']);
        $inactive = User::factory()->withRole('department_head')->create(['name' => 'R. Lim', 'status' => UserStatus::Inactive]);
        $head = User::factory()->withRole('department_head')->create();
        // Approving returns, stock adjustments or counts is not enough: head steps exist on PR/PO matrices only.
        $inventory = User::factory()->withRole('inventory_manager')->create(['name' => 'S. Tan']);
        // Approving purchase orders alone is enough.
        $finance = User::factory()->withRole('finance')->create();
        $put = fn (array $data) => $this->put(route('settings.departments.update', $production), $data);

        $put(['head_user_id' => $clerk->id, 'deputy_user_id' => $inactive->id])
            ->assertSessionHasErrors([
                'head_user_id' => 'M. Reyes cannot approve purchase requests or orders. Pick someone with an approve permission.',
                'deputy_user_id' => 'R. Lim is not an active user. Pick someone else.',
            ]);
        $put(['head_user_id' => $inventory->id])
            ->assertSessionHasErrors(['head_user_id' => 'S. Tan cannot approve purchase requests or orders. Pick someone with an approve permission.']);
        $put(['head_user_id' => $head->id, 'deputy_user_id' => $head->id])
            ->assertSessionHasErrors(['deputy_user_id' => 'The deputy must be someone other than the head.']);
        $put(['head_user_id' => 999999])
            ->assertSessionHasErrors(['head_user_id' => 'Select a valid user.']);
        $this->assertNull($production->fresh()?->head_user_id);

        $put(['head_user_id' => $finance->id, 'deputy_user_id' => $head->id])->assertSessionHasNoErrors();
        $this->assertSame($finance->id, $production->fresh()?->head_user_id);
    }

    public function test_a_person_leads_one_active_department_only(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $reyes = User::factory()->withRole('department_head')->create(['name' => 'M. Reyes']);
        $tan = User::factory()->withRole('ops_head')->create(['name' => 'S. Tan']);
        Department::factory()->create(['code' => 'PROD', 'head_user_id' => $reyes->id, 'deputy_user_id' => $tan->id]);
        $warehouse = Department::factory()->create(['code' => 'WH']);

        $this->put(route('settings.departments.update', $warehouse), ['head_user_id' => $reyes->id, 'deputy_user_id' => $tan->id])
            ->assertSessionHasErrors([
                'head_user_id' => 'M. Reyes already heads PROD.',
                'deputy_user_id' => 'S. Tan already is the deputy of PROD.',
            ]);
        // Nor can a member list pull them out of the department they lead.
        $this->put(route('settings.departments.update', $warehouse), ['user_ids' => [$reyes->id]])
            ->assertSessionHasErrors(['user_ids' => "M. Reyes heads PROD, so they stay in PROD. Change PROD's head or deputy first."]);
        $this->assertNull($warehouse->fresh()?->head_user_id);

        // Leading an inactive department does not count.
        $old = User::factory()->withRole('department_head')->create();
        Department::factory()->archived()->create(['head_user_id' => $old->id]);
        $this->put(route('settings.departments.update', $warehouse), ['head_user_id' => $old->id])->assertSessionHasNoErrors();
    }

    public function test_reactivating_a_department_does_not_lock_its_leaders_out_of_routing(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $reyes = User::factory()->withRole('department_head')->create(['name' => 'M. Reyes']);
        $old = Department::factory()->archived()->create(['code' => 'OLD', 'head_user_id' => $reyes->id]);
        $warehouse = Department::factory()->create(['code' => 'WH']);
        $this->put(route('settings.departments.update', $warehouse), ['head_user_id' => $reyes->id])->assertSessionHasNoErrors();

        // HR reactivates OLD: M. Reyes now heads two active departments.
        $this->patch(route('hr.departments.update', $old), ['code' => 'OLD', 'name' => $old->name, 'status' => 'active'])
            ->assertSessionHasNoErrors();

        // Each department's routing can still be saved while keeping M. Reyes.
        $this->put(route('settings.departments.update', $warehouse), ['head_user_id' => $reyes->id, 'cost_centre_code' => 'CC-9', 'user_ids' => [$reyes->id]])
            ->assertSessionHasNoErrors();
        $this->put(route('settings.departments.update', $old), ['head_user_id' => $reyes->id, 'cost_centre_code' => 'CC-8'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['CC-9', 'CC-8'], [$warehouse->fresh()?->cost_centre_code, $old->fresh()?->cost_centre_code]);
    }

    public function test_the_head_and_deputy_always_belong_to_their_department(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $warehouse = Department::factory()->create(['code' => 'WH']);
        $production = Department::factory()->create(['code' => 'PROD']);
        $head = User::factory()->withRole('department_head')->create(['department_id' => $warehouse->id]);
        $deputy = User::factory()->withRole('ops_head')->create();

        $this->put(route('settings.departments.update', $production), ['head_user_id' => $head->id, 'deputy_user_id' => $deputy->id, 'user_ids' => []])
            ->assertSessionHasNoErrors();
        $this->assertSame($production->id, $head->fresh()?->department_id);
        $this->assertSame($production->id, $deputy->fresh()?->department_id);

        // Without a user list, the head and deputy still join; the other members stay.
        $member = User::factory()->create(['department_id' => $warehouse->id]);
        $newHead = User::factory()->withRole('department_head')->create();
        $this->put(route('settings.departments.update', $warehouse), ['head_user_id' => $newHead->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($warehouse->id, $newHead->fresh()?->department_id);
        $this->assertSame($warehouse->id, $member->fresh()?->department_id);
    }

    public function test_editing_moves_people_between_departments(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $production = Department::factory()->create(['code' => 'PROD', 'name' => 'Production', 'cost_centre_code' => 'CC-1']);
        $warehouse = Department::factory()->create(['code' => 'WH', 'name' => 'Warehouse']);
        $stays = User::factory()->create(['department_id' => $production->id]);
        $leaves = User::factory()->create(['department_id' => $production->id]);
        $moves = User::factory()->create(['department_id' => $warehouse->id]);

        $this->put(route('settings.departments.update', $production), [
            'head_user_id' => null,
            'deputy_user_id' => null,
            'cost_centre_code' => '',
            'user_ids' => [$stays->id, $moves->id],
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('settings.departments.index');

        $this->assertNull($production->fresh()?->cost_centre_code);
        $this->assertSame($production->id, $stays->fresh()?->department_id);
        $this->assertSame($production->id, $moves->fresh()?->department_id);
        $this->assertNull($leaves->fresh()?->department_id);

        $log = ActivityLog::query()->where('event', 'department.routing_updated')->sole();
        $this->assertSame([$stays->id, $leaves->id], $log->properties['before']['user_ids'] ?? null);

        // Without user_ids the members stay as they are.
        $this->put(route('settings.departments.update', $warehouse), [])->assertSessionHasNoErrors();
        $this->assertSame($production->id, $moves->fresh()?->department_id);
    }

    public function test_hr_saves_leave_the_routing_fields_alone(): void
    {
        $head = User::factory()->withRole('department_head')->create();
        $deputy = User::factory()->withRole('ops_head')->create();
        $production = Department::factory()->create(['code' => 'PROD', 'name' => 'Production', 'head_user_id' => $head->id, 'deputy_user_id' => $deputy->id, 'cost_centre_code' => 'CC-100']);
        $member = User::factory()->create(['department_id' => $production->id]);

        $this->actingAs(User::factory()->withRole('hr_officer')->create())
            ->patch(route('hr.departments.update', $production), ['code' => 'PRD', 'name' => 'Plant production', 'status' => 'active'])
            ->assertSessionHasNoErrors();
        $this->patch(route('hr.departments.deactivate', $production))->assertSessionHasNoErrors();

        $department = $production->fresh();
        $this->assertSame(['PRD', 'Plant production', 'archived'], [$department?->code, $department?->name, $department?->status->value]);
        $this->assertSame([$head->id, $deputy->id, 'CC-100'], [$department?->head_user_id, $department?->deputy_user_id, $department?->cost_centre_code]);
        $this->assertSame($production->id, $member->fresh()?->department_id);
    }

    public function test_a_new_purchase_request_defaults_to_the_users_department(): void
    {
        $this->withoutVite();
        $production = Department::factory()->create(['code' => 'PROD']);
        $archived = Department::factory()->archived()->create();

        $this->actingAs(User::factory()->withRole('buyer')->create(['department_id' => $production->id]))
            ->get(route('purchasing.requests.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('options.default_department_id', $production->id));

        $this->actingAs(User::factory()->withRole('buyer')->create(['department_id' => $archived->id]))
            ->get(route('purchasing.requests.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('options.default_department_id', null));
    }
}
