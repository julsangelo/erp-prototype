<?php

use App\Auth\PermissionCatalogue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('role_id')->nullable()->after('email')->constrained()->restrictOnDelete();
        });

        $roleIds = DB::table('roles')->pluck('id', 'key');

        foreach (DB::table('users')->distinct()->pluck('role') as $legacyRole) {
            DB::table('users')
                ->where('role', $legacyRole)
                ->update(['role_id' => $roleIds[PermissionCatalogue::roleKeyForLegacyRole((string) $legacyRole)]]);
        }

        DB::table('users')->whereNull('role_id')->update(['role_id' => $roleIds['viewer']]);

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('role');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedBigInteger('role_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('role')->default('member');
        });

        $adminRoleId = DB::table('roles')->where('key', 'admin')->value('id');
        DB::table('users')->where('role_id', $adminRoleId)->update(['role' => 'admin']);

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('role_id');
        });
    }
};
