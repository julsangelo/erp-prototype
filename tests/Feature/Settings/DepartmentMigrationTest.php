<?php

namespace Tests\Feature\Settings;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DepartmentMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const array MIGRATIONS = [
        'database/migrations/2026_12_15_100001_add_heads_to_departments_and_users.php',
        'database/migrations/2026_12_15_100002_add_step_targets_to_approval_rules_and_steps.php',
        'database/migrations/2026_12_15_100003_grant_settings_departments_manage.php',
    ];

    public function test_the_department_migrations_roll_back_and_forward(): void
    {
        $this->assertTrue(Schema::hasColumns('departments', ['head_user_id', 'deputy_user_id', 'cost_centre_code']));
        $this->assertTrue(Schema::hasColumn('users', 'department_id'));
        $this->assertTrue(Schema::hasColumns('approval_rules', ['approver_type', 'approver_user_id', 'fallback_role_id']));
        $this->assertTrue(Schema::hasColumns('approval_steps', ['approver_type', 'assigned_user_id', 'fallback_role_id', 'assigned_as']));
        // Existing default rules became role targets.
        $this->assertSame(['role'], DB::table('approval_rules')->distinct()->pluck('approver_type')->all());

        $rule = DB::table('approval_rules')->orderBy('id')->first();
        $this->assertNotNull($rule);
        $fallbackRoleId = (int) DB::table('roles')->where('key', 'ops_head')->value('id');
        $approver = User::factory()->withRole('department_head')->create();
        $base = (array) $rule;
        unset($base['id']);
        // A head step with a fallback goes back to its fallback role; one without any role is removed.
        $headRule = DB::table('approval_rules')->insertGetId([...$base, 'approver_type' => 'head_of_department', 'approver_role_id' => null, 'fallback_role_id' => $fallbackRoleId]);
        $orphan = DB::table('approval_rules')->insertGetId([...$base, 'approver_type' => 'head_of_department', 'approver_role_id' => null, 'fallback_role_id' => null]);
        // A named-user step goes back to its fallback role too.
        $userRule = DB::table('approval_rules')->insertGetId([...$base, 'approver_type' => 'user', 'approver_role_id' => null, 'approver_user_id' => $approver->id, 'fallback_role_id' => $fallbackRoleId]);
        // An open assigned step survives with no role: the old engine lets anyone with the approve permission act
        // on it (accepted limitation of a rollback).
        $openStep = DB::table('approval_steps')->insertGetId([
            'company_id' => Company::current()->id,
            'document_type' => 'purchase_order',
            'document_id' => 1,
            'revision' => 1,
            'step' => 1,
            'approver_type' => 'head_of_department',
            'approver_role_id' => null,
            'assigned_user_id' => $approver->id,
            'assigned_as' => 'deputy',
            'fallback_role_id' => $fallbackRoleId,
            'status' => 'waiting',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Artisan::call('migrate:rollback', ['--path' => self::MIGRATIONS]);

        $this->assertFalse(Schema::hasColumn('departments', 'head_user_id'));
        $this->assertFalse(Schema::hasColumn('users', 'department_id'));
        $this->assertFalse(Schema::hasColumn('approval_rules', 'approver_type'));
        $this->assertFalse(Schema::hasColumn('approval_steps', 'assigned_user_id'));
        $this->assertFalse(Schema::hasColumn('approval_steps', 'assigned_as'));
        $this->assertSame($fallbackRoleId, (int) DB::table('approval_rules')->where('id', $userRule)->value('approver_role_id'));
        $openRow = DB::table('approval_steps')->where('id', $openStep)->first();
        $this->assertNotNull($openRow);
        $this->assertSame('waiting', $openRow->status);
        $this->assertNull($openRow->approver_role_id);
        $this->assertSame($fallbackRoleId, (int) DB::table('approval_rules')->where('id', $headRule)->value('approver_role_id'));
        $this->assertFalse(DB::table('approval_rules')->where('id', $orphan)->exists());

        Artisan::call('migrate');

        $this->assertTrue(Schema::hasColumn('departments', 'head_user_id'));
        $this->assertTrue(Schema::hasColumn('approval_steps', 'fallback_role_id'));
        $this->assertSame('role', DB::table('approval_rules')->where('id', $headRule)->value('approver_type'));
    }
}
