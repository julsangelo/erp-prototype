<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyRoleMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_legacy_roles_are_mapped_forward_and_admins_are_restored_on_rollback(): void
    {
        // Step back to the schema that still has users.role: drop activity log, settings, role_id.
        $this->rollBackToLegacyRoleSchema();
        $this->assertTrue(Schema::hasColumn('users', 'role'));
        $this->assertFalse(Schema::hasColumn('users', 'role_id'));

        foreach (['admin' => 'admin', 'member' => 'member', 'viewer' => 'viewer', 'owner' => 'odd'] as $email => $role) {
            DB::table('users')->insert(['name' => ucfirst($email), 'email' => "{$email}@example.com", 'password' => 'x', 'role' => $role]);
        }

        Artisan::call('migrate');

        $this->assertFalse(Schema::hasColumn('users', 'role'));
        $roleOf = fn (string $email): string => (string) DB::table('users')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('users.email', "{$email}@example.com")
            ->value('roles.key');
        $this->assertSame('admin', $roleOf('admin'));
        $this->assertSame('viewer', $roleOf('member'));
        $this->assertSame('viewer', $roleOf('viewer'));
        $this->assertSame('viewer', $roleOf('owner'));
        $this->assertSame(0, DB::table('users')->whereNull('role_id')->count());

        $this->rollBackToLegacyRoleSchema();

        $this->assertFalse(Schema::hasColumn('users', 'role_id'));
        $this->assertSame(
            ['admin' => 'admin', 'member' => 'member', 'viewer' => 'member', 'owner' => 'member'],
            DB::table('users')->orderBy('id')->pluck('role', 'name')->mapWithKeys(fn ($role, $name) => [strtolower((string) $name) => $role])->all(),
        );

        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('users', 'role_id'));
    }

    /**
     * Roll back everything from the role_id swap onwards (Phase 1 inventory tables, activity log, settings, role_id),
     * addressed by file name so later migrations do not shift the target.
     */
    private function rollBackToLegacyRoleSchema(): void
    {
        $files = collect(glob(database_path('migrations/*.php')))
            ->filter(fn (string $file): bool => strcmp(basename($file), '2026_12_07_000003_') >= 0)
            ->sort()
            ->values();

        Artisan::call('migrate:rollback', [
            '--path' => $files->map(fn (string $file): string => 'database/migrations/'.basename($file))->all(),
        ]);
    }
}
