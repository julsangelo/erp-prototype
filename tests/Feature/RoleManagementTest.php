<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\UserStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_index_lists_roles_and_permission_groups(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();
        User::factory()->count(2)->withRole('warehouse_clerk')->create();

        $this->actingAs($admin)->get(route('roles.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('roles/index')
            ->has('roles', 13)
            ->where('roles.2', [
                'id' => Role::forKey('warehouse_clerk')->id,
                'key' => 'warehouse_clerk',
                'name' => 'Warehouse Clerk',
                'description' => 'Receives, issues and moves stock.',
                'is_system' => true,
                'users_count' => 2,
                'permissions' => ['inventory.items.view', 'inventory.documents.create', 'inventory.documents.post', 'purchasing.requests.manage', 'purchasing.requests.create', 'purchasing.requests.view'],
            ])
            ->where('roles.0.users_count', 1)
            ->has('permissionGroups', 6)
            ->where('permissionGroups.5.label', 'Human Resources')
            ->where('permissionGroups.5.permissions', function ($permissions): bool {
                $keys = collect($permissions)->pluck('key');

                return $keys->contains('hr.payroll.audit.view') && $keys->contains('hr.payroll.settings.manage');
            })
            ->where('permissionGroups.0.group', 'administration')
            ->where('permissionGroups.0.label', 'Administration')
            ->where('permissionGroups.3.label', 'Purchasing and accounting')
            ->where('permissionGroups.1.permissions.11', [
                'key' => 'inventory.audit.view',
                'label' => 'View the activity log',
                'description' => 'Read the activity log',
                'is_new' => true,
            ])
            ->where('permissionGroups.1.permissions.0.is_new', false));
    }

    public function test_the_edit_page_receives_the_role_and_groups(): void
    {
        $this->withoutVite();
        $role = Role::forKey('viewer');

        $this->actingAs(User::factory()->admin()->create())->get(route('roles.edit', $role))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('roles/edit')
                ->where('role.key', 'viewer')
                ->where('role.permissions', ['inventory.items.view', 'inventory.reports.view', 'manufacturing.view', 'purchasing.orders.view', 'purchasing.requests.view'])
                ->has('permissionGroups', 6));
    }

    public function test_an_admin_can_update_a_role_and_the_change_is_logged(): void
    {
        $admin = User::factory()->admin()->create();
        $role = Role::forKey('warehouse_clerk');
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->assertFalse($clerk->hasPermission('inventory.counts.approve'));

        $this->actingAs($admin)->put(route('roles.update', $role), [
            'name' => 'Stock Clerk',
            'description' => 'Moves stock.',
            'permissions' => ['inventory.items.view', 'inventory.counts.approve'],
        ])->assertSessionHasNoErrors()
            ->assertRedirectToRoute('roles.index')
            ->assertInertiaFlash('message', 'Role updated.');

        $role->refresh();
        $this->assertSame('Stock Clerk', $role->name);
        $this->assertSame('warehouse_clerk', $role->key);
        $this->assertSame(['inventory.counts.approve', 'inventory.items.view'], $role->permissions()->orderBy('key')->pluck('key')->all());
        $this->assertTrue($clerk->fresh()?->hasPermission('inventory.counts.approve'));

        $entry = ActivityLog::query()->where('event', 'role.updated')->sole();
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertSame($role->id, $entry->subject_id);
        // assertEquals: MySQL's json type re-orders object keys (list order is kept), so only the content is compared.
        $this->assertEquals([
            'before' => [
                'name' => 'Warehouse Clerk',
                'description' => 'Receives, issues and moves stock.',
                'permissions' => ['inventory.documents.create', 'inventory.documents.post', 'inventory.items.view', 'purchasing.requests.create', 'purchasing.requests.manage', 'purchasing.requests.view'],
            ],
            'after' => [
                'name' => 'Stock Clerk',
                'description' => 'Moves stock.',
                'permissions' => ['inventory.counts.approve', 'inventory.items.view'],
            ],
        ], $entry->properties);
    }

    public function test_role_updates_are_validated(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('roles.update', Role::forKey('viewer')), [
            'name' => 'Administrator',
            'permissions' => ['inventory.items.view', 'inventory.teleport'],
        ])->assertSessionHasErrors([
            'name' => 'Another role already uses this name.',
            'permissions.1' => 'Select valid permissions.',
        ]);

        $this->put(route('roles.update', Role::forKey('viewer')), ['name' => ''])
            ->assertSessionHasErrors(['name' => 'Enter a role name.', 'permissions' => 'Send the list of granted permissions.']);

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_the_last_users_manage_grant_cannot_be_removed(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->admin()->create(['setup_pending' => true]);
        User::factory()->admin()->create(['status' => UserStatus::Inactive]);
        $adminRole = Role::forKey('admin');

        $this->actingAs($admin)->put(route('roles.update', $adminRole), [
            'name' => 'Administrator',
            'permissions' => ['inventory.items.view'],
        ])->assertSessionHasErrors(['permissions' => 'Keep at least one active user who can manage users and roles.']);

        $this->assertTrue($adminRole->permissions()->where('key', 'users.manage')->exists());
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_users_manage_can_move_to_another_role_that_has_an_active_user(): void
    {
        $admin = User::factory()->admin()->create();
        $peopleOps = Role::create(['key' => 'people_ops', 'name' => 'People Ops', 'is_system' => false]);
        $peopleOps->permissions()->attach(Permission::query()->where('key', 'users.manage')->value('id'));
        User::factory()->create(['role_id' => $peopleOps->id]);

        $this->actingAs($admin)->put(route('roles.update', Role::forKey('admin')), [
            'name' => 'Administrator',
            'permissions' => ['inventory.items.view'],
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('home');

        $this->assertFalse(Role::forKey('admin')->permissions()->where('key', 'users.manage')->exists());
    }

    public function test_an_empty_permission_list_cannot_lock_out_the_only_admin(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('roles.update', Role::forKey('admin')), ['name' => 'Administrator', 'permissions' => []])
            ->assertSessionHasErrors('permissions');

        $this->get(route('roles.index'))->assertOk();
    }

    public function test_the_only_remaining_manager_role_is_protected_when_its_other_holders_are_inactive(): void
    {
        $admin = User::factory()->admin()->create();
        $peopleOps = Role::create(['key' => 'people_ops', 'name' => 'People Ops', 'is_system' => false]);
        $peopleOps->permissions()->attach(Permission::query()->where('key', 'users.manage')->value('id'));
        User::factory()->create(['role_id' => $peopleOps->id, 'status' => UserStatus::Inactive]);

        $this->actingAs($admin)->put(route('roles.update', Role::forKey('admin')), ['name' => 'Administrator', 'permissions' => ['inventory.items.view']])
            ->assertSessionHasErrors('permissions');
    }

    public function test_two_admins_sharing_the_role_cannot_strip_users_manage_from_it(): void
    {
        $self = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();

        $this->actingAs($self)->put(route('roles.update', Role::forKey('admin')), ['name' => 'Administrator', 'permissions' => ['inventory.items.view']])
            ->assertSessionHasErrors('permissions');

        // The role is the only source of users.manage, so removing it would lock every admin out.
        $this->assertTrue($self->fresh()?->hasPermission('users.manage'));
        $this->assertTrue($other->fresh()?->hasPermission('users.manage'));
    }

    public function test_renaming_the_admin_role_keeps_its_permissions(): void
    {
        $admin = User::factory()->admin()->create();
        $keys = Role::forKey('admin')->permissions()->pluck('key')->sort()->values()->all();

        $this->actingAs($admin)->put(route('roles.update', Role::forKey('admin')), ['name' => 'Super Admin', 'permissions' => $keys])
            ->assertSessionHasNoErrors()->assertRedirectToRoute('roles.index');

        $this->assertSame($keys, Role::forKey('admin')->permissions()->pluck('key')->sort()->values()->all());
    }
}
