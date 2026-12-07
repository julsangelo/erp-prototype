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
        // Step back to the schema that still has users.role: roll back role_id and every later migration.
        Artisan::call('migrate:rollback', ['--step' => $this->stepsBackToLegacyRole()]);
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

        Artisan::call('migrate:rollback', ['--step' => $this->stepsBackToLegacyRole()]);

        $this->assertFalse(Schema::hasColumn('users', 'role_id'));
        $this->assertSame(
            ['admin' => 'admin', 'member' => 'member', 'viewer' => 'member', 'owner' => 'member'],
            DB::table('users')->orderBy('id')->pluck('role', 'name')->mapWithKeys(fn ($role, $name) => [strtolower((string) $name) => $role])->all(),
        );

        Artisan::call('migrate');
        $this->assertTrue(Schema::hasColumn('users', 'role_id'));
    }

    /**
     * Number of migrations from the users.role → role_id migration onwards (later modules add more).
     */
    private function stepsBackToLegacyRole(): int
    {
        $files = glob(database_path('migrations/*.php')) ?: [];

        return count(array_filter($files, fn (string $file): bool => strcmp(basename($file), '2026_12_07_000003') >= 0));
    }
}
