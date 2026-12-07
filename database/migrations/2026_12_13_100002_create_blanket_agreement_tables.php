<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P3 blanket agreements: one price per item for a validity period, released in call-offs
 * (purchase order lines pointing at the agreement line).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blanket_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->date('valid_from');
            $table->date('valid_to');
            $table->string('currency', 3)->default('PHP');
            $table->string('status', 20)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
            $table->index(['supplier_id', 'status']);
        });

        Schema::create('blanket_agreement_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('agreement_id')->constrained('blanket_agreements')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('uom_id')->constrained('uoms');
            $table->decimal('qty_agreed', 18, 4);
            $table->decimal('qty_called_off', 18, 4)->default(0);
            $table->decimal('unit_price', 18, 6);
            $table->decimal('min_call_off_qty', 18, 4)->nullable();
            $table->decimal('overrun_pct', 7, 4)->default(0);
            $table->timestamps();

            $table->index(['item_id', 'uom_id']);
        });

        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            $table->foreignId('agreement_line_id')->nullable()->constrained('blanket_agreement_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('agreement_line_id');
        });
        Schema::dropIfExists('blanket_agreement_lines');
        Schema::dropIfExists('blanket_agreements');
    }
};
