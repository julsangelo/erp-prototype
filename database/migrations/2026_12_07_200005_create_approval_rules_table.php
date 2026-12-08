<?php

use Database\Seeders\DefaultApprovalMatrixSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('document_type');
            $table->foreignId('department_id')->nullable()->constrained();
            $table->decimal('min_amount', 18, 4)->default(0);
            $table->decimal('max_amount', 18, 4)->nullable();
            $table->unsignedTinyInteger('step');
            $table->foreignId('approver_role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'document_type', 'status']);
        });

        // A fresh install starts with the default matrix (Department head / Ops head / Finance).
        (new DefaultApprovalMatrixSeeder)->run();
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_rules');
    }
};
