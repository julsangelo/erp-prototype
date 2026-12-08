<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 20);
            $table->string('name');
            $table->string('trade_name')->nullable();
            $table->string('tin', 17)->nullable();
            $table->string('vat_status')->default('vat');
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('contact_person')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('default_ewt_atc', 10)->nullable();
            $table->decimal('default_ewt_rate', 7, 4)->nullable();
            $table->string('service_ewt_atc', 10)->nullable();
            $table->decimal('service_ewt_rate', 7, 4)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(30);
            $table->char('currency', 3)->default('PHP');
            $table->string('match_mode')->default('three_way');
            $table->decimal('qty_tolerance_pct', 7, 4)->nullable();
            $table->decimal('price_tolerance_pct', 7, 4)->nullable();
            $table->decimal('price_tolerance_amount', 18, 4)->nullable();
            $table->string('default_line_type')->default('stock');
            $table->boolean('is_preferred')->default(false);
            $table->text('notes')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
