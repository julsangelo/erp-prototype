<?php

namespace Tests\Feature;

use App\Auth\PermissionCatalogue;
use App\Inventory\Enums\Feature;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\UserStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PermissionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, array{string, string, bool}> */
    public static function protectedRoutes(): array
    {
        return [
            'users.index' => ['get', 'users.index', false],
            'users.create' => ['get', 'users.create', false],
            'users.store' => ['post', 'users.store', false],
            'users.show' => ['get', 'users.show', true],
            'users.edit' => ['get', 'users.edit', true],
            'users.update' => ['put', 'users.update', true],
            'users.destroy' => ['delete', 'users.destroy', true],
            'users.resend-setup' => ['post', 'users.resend-setup', true],
            'roles.index' => ['get', 'roles.index', false],
            'roles.edit' => ['get', 'roles.edit', true],
            'roles.update' => ['put', 'roles.update', true],
            'inventory.settings.edit' => ['get', 'inventory.settings.edit', false],
            'inventory.settings.update' => ['put', 'inventory.settings.update', false],
            'activity.index' => ['get', 'activity.index', false],
            'activity.export' => ['get', 'activity.export', false],
        ];
    }

    #[DataProvider('protectedRoutes')]
    public function test_guests_are_sent_to_sign_in(string $method, string $name, bool $needsModel): void
    {
        $this->call(strtoupper($method), $this->url($name, $needsModel))->assertRedirectToRoute('login');
        $this->assertGuest();
    }

    #[DataProvider('protectedRoutes')]
    public function test_users_without_the_permission_key_are_forbidden(string $method, string $name, bool $needsModel): void
    {
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->call(strtoupper($method), $this->url($name, $needsModel))->assertForbidden();
    }

    public function test_each_screen_is_gated_by_its_own_key(): void
    {
        $this->withoutVite();
        $settingsOnly = User::factory()->create(['role_id' => $this->roleWith(['inventory.settings.manage'])->id]);
        $auditOnly = User::factory()->create(['role_id' => $this->roleWith(['inventory.audit.view'])->id]);

        $this->actingAs($settingsOnly)->get(route('inventory.settings.edit'))->assertOk();
        $this->get(route('users.index'))->assertForbidden();
        $this->get(route('roles.index'))->assertForbidden();
        $this->get(route('activity.index'))->assertForbidden();

        $this->actingAs($auditOnly)->get(route('activity.index'))->assertOk();
        $this->get(route('inventory.settings.edit'))->assertForbidden();
        $this->get(route('users.index'))->assertForbidden();
    }

    public function test_home_routes_by_permission(): void
    {
        $this->withoutVite();

        $this->actingAs(User::factory()->admin()->create())->get(route('home'))->assertRedirectToRoute('inventory.overview');
        $this->actingAs(User::factory()->create())->get(route('home'))->assertRedirectToRoute('inventory.overview');

        $usersOnly = User::factory()->create(['role_id' => $this->roleWith(['users.manage'])->id]);
        $this->actingAs($usersOnly)->get(route('home'))->assertRedirectToRoute('users.index');

        $settingsOnly = User::factory()->create(['role_id' => $this->roleWith(['inventory.settings.manage'])->id]);
        $this->actingAs($settingsOnly)->get(route('home'))->assertRedirectToRoute('inventory.settings.edit');

        $this->actingAs(User::factory()->create(['role_id' => $this->roleWith([])->id]))->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('welcome'));
    }

    public function test_a_gate_is_defined_for_every_catalogue_key(): void
    {
        $admin = User::factory()->admin()->create();
        $viewer = User::factory()->create();

        foreach (array_keys(PermissionCatalogue::permissions()) as $key) {
            $this->assertTrue(Gate::has($key), "Gate {$key} is not defined.");
            $this->assertTrue(Gate::forUser($admin)->allows($key), "Admin is missing {$key}.");
        }

        $this->assertSame(['inventory.items.view', 'inventory.reports.view', 'manufacturing.view', 'purchasing.orders.view', 'purchasing.requests.view'], $viewer->permissionKeys());
        $this->assertFalse(Gate::forUser($viewer)->allows('users.manage'));
    }

    public function test_catalogue_roles_get_the_documented_permissions(): void
    {
        $this->assertSame([
            'hr.audit.view',
            'hr.departments.manage',
            'hr.departments.view',
            'hr.employees.manage',
            'hr.employees.private.manage',
            'hr.employees.private.view',
            'hr.employees.view',
            'hr.leave.approve',
            'hr.leave.manage',
            'hr.leave.request',
            'hr.leave.view',
            'hr.overview.view',
            'hr.positions.manage',
            'hr.positions.view',
            'hr.schedules.manage',
            'hr.schedules.view',
            'hr.settings.manage',
            'hr.timekeeping.approve',
            'hr.timekeeping.import',
            'hr.timekeeping.manage',
            'hr.timekeeping.view',
            'hr.worksites.manage',
            'hr.worksites.view',
        ], User::factory()->withRole('hr_officer')->create()->permissionKeys());
        $this->assertSame([
            'hr.employees.view',
            'hr.payroll.audit.view',
            'hr.payroll.compensation.manage',
            'hr.payroll.compensation.view',
            'hr.payroll.components.manage',
            'hr.payroll.employee_details.manage',
            'hr.payroll.employee_details.view',
            'hr.payroll.rules.manage',
            'hr.payroll.rules.view',
            'hr.payroll.runs.manage',
            'hr.payroll.runs.view',
            'hr.payroll.settings.manage',
            'hr.schedules.view',
            'hr.timekeeping.view',
        ], User::factory()->withRole('payroll_officer')->create()->permissionKeys());
        $departmentHead = User::factory()->withRole('department_head')->create();
        $this->assertTrue($departmentHead->can('hr.employees.team.view'));
        $this->assertTrue($departmentHead->can('hr.leave.approve'));
        $this->assertTrue($departmentHead->can('hr.timekeeping.approve'));
        $this->assertSame([], User::factory()->withRole('employee')->create()->permissionKeys());
        $finance = User::factory()->withRole('finance')->create();
        $this->assertTrue($finance->can('hr.payroll.audit.view'));
        $this->assertTrue($finance->can('hr.payroll.runs.view'));
        $this->assertTrue($finance->can('hr.payroll.rules.view'));
        $this->assertFalse($finance->can('hr.payroll.rules.manage'));
        $this->assertFalse($finance->can('hr.payroll.runs.manage'));
        $this->assertFalse($finance->can('hr.payroll.components.manage'));

        $this->assertSame(
            ['inventory.items.view', 'inventory.costs.view', 'inventory.backdate', 'inventory.reports.view', 'inventory.audit.view', 'inventory.recost.run', 'inventory.recost.post', 'manufacturing.view', 'accounting.journals.post', 'accounting.ledger.view', 'accounting.accounts.manage', 'purchasing.orders.view', 'purchasing.prices.view', 'purchasing.requests.view'],
            PermissionCatalogue::roles()['accountant']['permissions'],
        );

        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->assertSame(
            ['inventory.documents.create', 'inventory.documents.post', 'inventory.items.view', 'purchasing.requests.create', 'purchasing.requests.manage', 'purchasing.requests.view'],
            $clerk->permissionKeys(),
        );
    }

    public function test_inactive_and_setup_pending_users_have_no_permissions(): void
    {
        $inactive = User::factory()->admin()->create(['status' => UserStatus::Inactive]);
        $pending = User::factory()->admin()->create(['setup_pending' => true]);
        $active = User::factory()->admin()->create();

        $this->assertSame([], $inactive->permissionKeys());
        $this->assertFalse($inactive->hasPermission('users.manage'));
        $this->assertFalse(Gate::forUser($inactive)->allows('users.manage'));

        $this->assertSame([], $pending->permissionKeys());
        $this->assertFalse(Gate::forUser($pending)->allows('inventory.settings.manage'));

        $this->assertTrue($active->hasPermission('users.manage'));
    }

    public function test_permission_keys_follow_a_role_change_on_the_same_instance(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->hasPermission('users.manage'));

        $user->role_id = Role::forKey('admin')->id;

        $this->assertTrue($user->hasPermission('users.manage'));
    }

    public function test_shared_props_contain_the_user_permissions_and_features(): void
    {
        $this->withoutVite();
        $user = User::factory()->withRole('accountant')->create();

        $this->actingAs($user)->get(route('inventory.overview'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user', ['id' => $user->id, 'name' => $user->name, 'email' => $user->email])
            ->where('auth.permissions', $user->permissionKeys())
            ->has('features', count(Feature::cases()))
            ->where('features.manufacturing', true)
            ->where('features.serials', false)
            ->where('inventory', ['profile' => 'manufacturing', 'profile_label' => 'Manufacturing']));
    }

    public function test_guests_share_no_user_permissions_or_features(): void
    {
        $this->withoutVite();

        $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/sign-in')
            ->where('auth.user', null)
            ->where('auth.permissions', [])
            ->where('features', [])
            ->where('inventory', null));
    }

    public function test_permissions_sync_is_idempotent_and_keeps_custom_roles(): void
    {
        $custom = $this->roleWith(['inventory.items.view', 'hr.overview.view']);
        $extra = Permission::query()->where('key', 'hr.audit.view')->firstOrFail();
        Role::forKey('payroll_officer')->permissions()->attach($extra);
        $expectedGrants = array_sum(array_map(fn (array $role): int => count($role['permissions']), PermissionCatalogue::roles())) + 3;

        $this->artisan('permissions:sync')->assertSuccessful();
        $this->artisan('permissions:sync')->assertSuccessful();

        $this->assertDatabaseCount('permissions', count(PermissionCatalogue::permissions()));
        $this->assertDatabaseCount('roles', count(PermissionCatalogue::roles()) + 1);
        $this->assertDatabaseCount('permission_role', $expectedGrants);
        $this->assertModelExists($custom);
        $this->assertSame(['hr.overview.view', 'inventory.items.view'], $custom->permissions()->orderBy('key')->pluck('key')->all());
        $this->assertTrue(Role::forKey('payroll_officer')->permissions()->whereKey($extra->id)->exists());
    }

    public function test_permissions_sync_restores_missing_catalogue_entries(): void
    {
        Permission::query()->where('key', 'inventory.qc.release')->delete();
        Role::query()->where('key', 'viewer')->update(['name' => 'Renamed']);

        $this->artisan('permissions:sync')->assertSuccessful();

        $this->assertDatabaseHas('permissions', ['key' => 'inventory.qc.release', 'group' => 'inventory']);
        $this->assertDatabaseHas('roles', ['key' => 'viewer', 'name' => 'Viewer', 'is_system' => true]);
        $this->assertTrue(Role::forKey('inventory_manager')->permissions()->where('key', 'inventory.qc.release')->exists());
    }

    public function test_role_for_key_recreates_the_catalogue_when_roles_are_missing(): void
    {
        DB::table('permission_role')->delete();
        DB::table('roles')->whereNotIn('key', ['admin', 'viewer'])->delete();

        $this->assertSame('warehouse_clerk', Role::forKey('warehouse_clerk')->key);
    }

    /** @param list<string> $keys */
    private function roleWith(array $keys): Role
    {
        $role = Role::create(['key' => 'custom_'.count(Role::all()), 'name' => 'Custom '.count(Role::all()), 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('key', $keys)->pluck('id')->all());

        return $role;
    }

    private function url(string $name, bool $needsModel): string
    {
        if (! $needsModel) {
            return route($name);
        }

        return str_starts_with($name, 'roles.')
            ? route($name, Role::forKey('viewer'))
            : route($name, User::factory()->create(['setup_pending' => true]));
    }
}
