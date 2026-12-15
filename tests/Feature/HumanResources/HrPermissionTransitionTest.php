<?php

namespace Tests\Feature\HumanResources;

use App\Auth\PermissionCatalogue;
use App\Models\Department;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class HrPermissionTransitionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_legacy_custom_grants_are_preserved_and_only_equivalent_abilities_are_mapped_once(): void
    {
        $this->withoutVite();
        $role = Role::query()->create(['key' => 'legacy_hr_test', 'name' => 'Legacy HR test']);
        $legacyView = Permission::query()->create(['key' => 'hr.organization.view', 'label' => 'Legacy organization', 'group' => 'hr']);
        $legacyManage = Permission::query()->create(['key' => 'hr.organization.manage', 'label' => 'Legacy management', 'group' => 'hr']);
        $legacyPayroll = Permission::query()->create(['key' => 'payroll.audit.view', 'label' => 'Legacy payroll', 'group' => 'payroll']);
        $role->permissions()->attach([$legacyView->id, $legacyPayroll->id]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $managerAbility = Role::query()->create(['key' => 'legacy_org_manager', 'name' => 'Legacy organization manager']);
        $managerAbility->permissions()->attach($legacyManage->id);
        $manager = User::factory()->create(['role_id' => $managerAbility->id]);
        $expected = ['hr.departments.view', 'hr.payroll.audit.view', 'hr.worksites.view'];

        $this->assertSame($expected, $user->permissionKeys());
        $this->actingAs($user)->get(route('hr.worksites.index'))->assertOk();
        $this->post(route('hr.worksites.store'), [])->assertForbidden();
        $this->get(route('hr.positions.index'))->assertForbidden();

        $migration = require database_path('migrations/2026_12_09_041040_sync_hr_feature_permissions.php');
        $migration->up();

        $this->assertSame($expected, $user->fresh()->permissionKeys());
        $this->assertSame(['hr.departments.manage', 'hr.worksites.manage'], $manager->fresh()->permissionKeys());
        $this->assertDatabaseHas('permission_role', ['role_id' => $role->id, 'permission_id' => $legacyView->id]);
        $this->assertDatabaseHas('permissions', ['id' => $legacyPayroll->id, 'group' => PermissionCatalogue::RETIRED_GROUP]);

        $this->actingAs(User::factory()->admin()->create())->get(route('roles.edit', $role))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('permissionGroups', fn ($groups): bool => collect($groups)->pluck('group')->doesntContain('payroll'))
                ->where('role.permissions', fn ($keys): bool => collect($keys)->sort()->values()->all() === $expected));

        $newPayroll = Permission::query()->where('key', 'hr.payroll.audit.view')->sole();
        $role->permissions()->detach($newPayroll->id);
        $migration->up();

        $this->assertFalse($user->fresh()->can('hr.payroll.audit.view'));
        $this->assertDatabaseHas('permission_role', ['role_id' => $role->id, 'permission_id' => $legacyPayroll->id]);
    }

    public function test_purchasing_settings_grants_cannot_mutate_departments(): void
    {
        $this->withoutVite();
        $role = Role::query()->create(['key' => 'purchasing_settings_test', 'name' => 'Purchasing settings test']);
        $role->permissions()->attach(Permission::query()->where('key', 'purchasing.settings.manage')->sole()->id);
        $this->actingAs(User::factory()->create(['role_id' => $role->id]));
        $department = Department::factory()->create();

        $this->get(route('purchasing.settings.edit'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('departments.0.id', $department->id));
        $this->get(route('hr.departments.index'))->assertForbidden();
        $this->post(route('hr.departments.store'), [])->assertForbidden();
        $this->patch(route('hr.departments.update', $department), [])->assertForbidden();
        $this->patch(route('hr.departments.deactivate', $department))->assertForbidden();
        $this->post('/settings/purchasing/departments', [])->assertNotFound();
        $this->put('/settings/purchasing/departments/'.$department->id, [])->assertNotFound();
    }
}
