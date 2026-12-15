<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_statutory_rule_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('agency', 16);
            $table->string('rule_type', 24);
            $table->string('table_frequency', 16);
            $table->date('effective_from');
            $table->date('effective_until');
            $table->string('distribution', 32);
            $table->string('rounding_mode', 16);
            $table->unsignedTinyInteger('rounding_scale');
            $table->json('brackets');
            $table->json('earning_treatments');
            $table->string('source_url', 2048)->nullable();
            $table->string('source_reference')->nullable();
            $table->date('source_published_on')->nullable();
            $table->date('source_effective_on')->nullable();
            $table->date('source_coverage_until')->nullable();
            $table->string('status', 12)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_notes')->nullable();
            $table->foreignId('retired_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('retired_at')->nullable();
            $table->foreignId('replaces_version_id')->nullable()->constrained('payroll_statutory_rule_versions');
            $table->timestamps();
            $table->index(['company_id', 'status', 'agency', 'table_frequency', 'effective_from'], 'payroll_statutory_coverage');
        });

        (new PermissionSynchronizer)->sync(['hr.payroll.rules.view', 'hr.payroll.rules.manage']);
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_statutory_rule_versions');
    }
};
