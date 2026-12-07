<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4A: production-close variances per cause (standard cost output: material usage 5181, yield/scrap 5182,
 * labour efficiency 5183, overhead 5184; other output: one production variance row, 5185).
 * amount > 0 is unfavourable (debit to the variance account), < 0 favourable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_order_variances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('production_order_id')->constrained();
            $table->string('cause', 40);
            $table->string('account', 30);
            $table->decimal('amount', 18, 4);
            $table->string('detail')->nullable();
            $table->timestamps();
            $table->index(['production_order_id', 'cause']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_order_variances');
    }
};
