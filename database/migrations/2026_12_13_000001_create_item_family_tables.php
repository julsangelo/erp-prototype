<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_families', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 40);
            $table->string('name');
            $table->string('item_class')->default('finished_good');
            $table->foreignId('category_id')->nullable()->constrained('item_categories');
            $table->foreignId('base_uom_id')->constrained('uoms');
            $table->string('tracking')->default('none');
            $table->string('removal_strategy')->default('fifo');
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('item_attributes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('family_id')->constrained('item_families')->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['family_id', 'name']);
        });

        Schema::create('item_attribute_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attribute_id')->constrained('item_attributes')->cascadeOnDelete();
            $table->string('value', 60);
            $table->string('code', 20);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['attribute_id', 'value']);
            $table->unique(['attribute_id', 'code']);
        });

        Schema::table('items', function (Blueprint $table): void {
            $table->foreignId('family_id')->nullable()->after('company_id')->constrained('item_families');
        });

        Schema::create('item_variant_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('item_id')->constrained('items')->cascadeOnDelete();
            $table->foreignId('attribute_value_id')->constrained('item_attribute_values');

            $table->unique(['item_id', 'attribute_value_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_variant_values');
        Schema::table('items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('family_id');
        });
        Schema::dropIfExists('item_attribute_values');
        Schema::dropIfExists('item_attributes');
        Schema::dropIfExists('item_families');
    }
};
