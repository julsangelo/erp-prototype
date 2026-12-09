<?php

namespace Tests\Feature\Settings;

use App\Auth\PermissionCatalogue;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Department;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\UserStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Departments 1: Settings > Departments with head, deputy, cost centre and assigned users.
 */
class DepartmentSettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_key_is_in_the_catalogue_for_administrators(): void
    {
        $this->assertSame(['label' => 'Manage departments', 'group' => 'administration'], PermissionCatalogue::permissions()['settings.departments.manage']);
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

        foreach (['buyer', 'department_head', 'ops_head', 'finance', 'inventory_manager', 'viewer'] as $role) {
            $user = User::factory()->withRole($role)->create();

            $this->actingAs($user)->get(route('settings.departments.index'))->assertForbidden();
            $this->actingAs($user)->post(route('settings.departments.store'), ['code' => 'X', 'name' => 'X'])->assertForbidden();
            $this->actingAs($user)->put(route('settings.departments.update', $department), ['code' => 'X', 'name' => 'X', 'status' => 'active'])->assertForbidden();
        }

        $this->assertDatabaseCount('departments', 1);
    }

    public function test_departments_are_added_with_head_deputy_cost_centre_and_people(): void
    {
        $admin = User::factory()->admin()->create();
        $head = User::factory()->withRole('department_head')->create();
        $deputy = User::factory()->withRole('ops_head')->create();
        $clerk = User::factory()->withRole('warehouse_clerk')->create();

        $this->actingAs($admin)
            ->post(route('settings.departments.store'), [
                'code' => ' prod ',
                'name' => 'Production',
                'head_user_id' => $head->id,
                'deputy_user_id' => $deputy->id,
                'cost_centre_code' => ' cc-100 ',
                'user_ids' => [$clerk->id, $head->id],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('settings.departments.index');

        $department = Department::query()->sole();
        $this->assertSame('PROD', $department->code);
        $this->assertSame(Company::current()->id, $department->company_id);
        $this->assertSame($admin->id, $department->created_by);
        $this->assertSame($head->id, $department->head_user_id);
        $this->assertSame($deputy->id, $department->deputy_user_id);
        $this->assertSame('CC-100', $department->cost_centre_code);
        $this->assertSame($department->id, $clerk->fresh()?->department_id);
        $this->assertSame($department->id, $head->fresh()?->department_id);
        // The deputy was left out of the list but always belongs to the department.
        $this->assertSame($department->id, $deputy->fresh()?->department_id);

        $log = ActivityLog::query()->where('event', 'department.created')->sole();
        $this->assertSame($head->id, $log->properties['after']['head_user_id'] ?? null);

        $this->post(route('settings.departments.store'), ['code' => 'PROD', 'name' => 'Again'])
            ->assertSessionHasErrors(['code' => 'Another department already uses this code.']);
        $this->post(route('settings.departments.store'), ['code' => 'A B', 'name' => ''])
            ->assertSessionHasErrors(['code' => 'Use letters, numbers and dashes only.', 'name' => 'Enter the department name.']);
    }

    public function test_a_head_or_deputy_must_be_an_active_user_who_can_approve_requests_or_orders(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $clerk = User::factory()->withRole('warehouse_clerk')->create(['name' => 'M. Reyes']);
        $inactive = User::factory()->withRole('department_head')->create(['name' => 'R. Lim', 'status' => UserStatus::Inactive]);
        $head = User::factory()->withRole('department_head')->create();
        // Approving returns, stock adjustments or counts is not enough: head steps exist on PR/PO matrices only.
        $inventory = User::factory()->withRole('inventory_manager')->create(['name' => 'S. Tan']);
        // Approving purchase orders alone is enough.
        $finance = User::factory()->withRole('finance')->create();

        $this->post(route('settings.departments.store'), ['code' => 'PROD', 'name' => 'Production', 'head_user_id' => $clerk->id, 'deputy_user_id' => $inactive->id])
            ->assertSessionHasErrors([
                'head_user_id' => 'M. Reyes cannot approve purchase requests or orders. Pick someone with an approve permission.',
                'deputy_user_id' => 'R. Lim is not an active user. Pick someone else.',
            ]);
        $this->post(route('settings.departments.store'), ['code' => 'PROD', 'name' => 'Production', 'head_user_id' => $inventory->id])
            ->assertSessionHasErrors(['head_user_id' => 'S. Tan cannot approve purchase requests or orders. Pick someone with an approve permission.']);
        $this->post(route('settings.departments.store'), ['code' => 'PROD', 'name' => 'Production', 'head_user_id' => $head->id, 'deputy_user_id' => $head->id])
            ->assertSessionHasErrors(['deputy_user_id' => 'The deputy must be someone other than the head.']);
        $this->post(route('settings.departments.store'), ['code' => 'PROD', 'name' => 'Production', 'head_user_id' => 999999])
            ->assertSessionHasErrors(['head_user_id' => 'Select a valid user.']);
        $this->assertDatabaseCount('departments', 0);

        $this->post(route('settings.departments.store'), ['code' => 'WH', 'name' => 'Warehouse', 'head_user_id' => $finance->id, 'deputy_user_id' => $head->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($finance->id, Department::query()->sole()->head_user_id);
    }

    public function test_the_head_and_deputy_always_belong_to_their_department(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $warehouse = Department::factory()->create(['code' => 'WH']);
        $head = User::factory()->withRole('department_head')->create(['department_id' => $warehouse->id]);
        $deputy = User::factory()->withRole('ops_head')->create();

        $this->post(route('settings.departments.store'), ['code' => 'PROD', 'name' => 'Production', 'head_user_id' => $head->id, 'deputy_user_id' => $deputy->id, 'user_ids' => []])
            ->assertSessionHasNoErrors();
        $production = Department::query()->where('code', 'PROD')->sole();
        $this->assertSame($production->id, $head->fresh()?->department_id);
        $this->assertSame($production->id, $deputy->fresh()?->department_id);

        // Without a user list, the head and deputy still join; the other members stay.
        $member = User::factory()->create(['department_id' => $warehouse->id]);
        $newHead = User::factory()->withRole('department_head')->create();
        $this->put(route('settings.departments.update', $warehouse), ['code' => 'WH', 'name' => 'Warehouse', 'status' => 'active', 'head_user_id' => $newHead->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($warehouse->id, $newHead->fresh()?->department_id);
        $this->assertSame($warehouse->id, $member->fresh()?->department_id);
    }

    public function test_editing_moves_people_between_departments_and_archives(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $production = Department::factory()->create(['code' => 'PROD', 'name' => 'Production']);
        $warehouse = Department::factory()->create(['code' => 'WH', 'name' => 'Warehouse']);
        $stays = User::factory()->create(['department_id' => $production->id]);
        $leaves = User::factory()->create(['department_id' => $production->id]);
        $moves = User::factory()->create(['department_id' => $warehouse->id]);

        $this->put(route('settings.departments.update', $production), [
            'code' => 'PROD',
            'name' => 'Production floor',
            'status' => 'archived',
            'head_user_id' => null,
            'deputy_user_id' => null,
            'cost_centre_code' => '',
            'user_ids' => [$stays->id, $moves->id],
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('settings.departments.index');

        $this->assertSame('Production floor', $production->fresh()?->name);
        $this->assertSame('archived', $production->fresh()?->status->value);
        $this->assertNull($production->fresh()?->cost_centre_code);
        $this->assertSame($production->id, $stays->fresh()?->department_id);
        $this->assertSame($production->id, $moves->fresh()?->department_id);
        $this->assertNull($leaves->fresh()?->department_id);

        $log = ActivityLog::query()->where('event', 'department.updated')->sole();
        $this->assertSame([$stays->id, $leaves->id], $log->properties['before']['user_ids'] ?? null);

        // Without user_ids the members stay as they are.
        $this->put(route('settings.departments.update', $warehouse), ['code' => 'WH', 'name' => 'Warehouse', 'status' => 'active'])
            ->assertSessionHasNoErrors();
        $this->assertSame($production->id, $moves->fresh()?->department_id);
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
