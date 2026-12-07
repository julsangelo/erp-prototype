<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained();
            $table->string('business_profile');
            $table->json('features');
            $table->string('default_costing_method')->default('moving_average');
            $table->date('stock_frozen_until')->nullable();
            $table->decimal('over_receipt_tolerance_pct', 5, 2)->default(5);
            $table->unsignedSmallInteger('retention_years')->default(10);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_settings');
    }
};
