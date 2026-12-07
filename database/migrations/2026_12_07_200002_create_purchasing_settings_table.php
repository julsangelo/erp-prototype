<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchasing_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained();
            $table->string('business_profile');
            $table->json('features');
            $table->string('default_match_mode')->default('three_way');
            $table->decimal('qty_tolerance_pct', 7, 4)->default(2);
            $table->decimal('price_tolerance_pct', 7, 4)->default(1);
            $table->decimal('price_tolerance_amount', 18, 4)->default(500);
            $table->boolean('prices_include_vat')->default(false);
            $table->boolean('ewt_enabled')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchasing_settings');
    }
};
