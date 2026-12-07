<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('supplier_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->string('supplier_sku', 60)->nullable();
            $table->foreignId('uom_id')->constrained();
            $table->decimal('min_qty', 18, 4)->default(0);
            $table->decimal('unit_price', 18, 6);
            $table->char('currency', 3)->default('PHP');
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['supplier_id', 'item_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_prices');
    }
};
