<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P3 import shipments (SHP) and local landed costs (LC): the document, the receipt lines it is
 * spread over, its charges (own currency and rate, in PHP for allocation) and the allocation stored at post.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landed_costs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->string('kind', 10);
            $table->string('status', 20)->default('draft');
            $table->string('split_method', 10)->default('value');
            $table->date('posting_date');
            $table->string('reference', 100)->nullable();
            $table->string('notes', 1000)->nullable();
            // PHP: charges taken into the cost, and import VAT kept out of it.
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('total_input_vat', 18, 4)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'kind', 'status']);
        });

        Schema::create('landed_cost_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            // The posted goods receipt line that gets the cost.
            $table->foreignId('stock_document_line_id')->constrained('stock_document_lines');
            $table->decimal('basis_qty', 18, 4);
            $table->decimal('basis_value', 18, 4);
            $table->decimal('basis_weight', 18, 4)->nullable();
            $table->decimal('basis_volume', 18, 4)->nullable();
            $table->timestamps();

            $table->unique(['landed_cost_id', 'stock_document_line_id']);
            $table->index('stock_document_line_id');
        });

        Schema::create('landed_cost_charges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->string('charge_type', 20);
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 200)->nullable();
            $table->string('currency', 3)->default('PHP');
            $table->decimal('fx_rate', 18, 6)->default(1);
            $table->decimal('amount', 18, 4);
            $table->decimal('amount_php', 18, 4);
            $table->string('treatment', 10)->default('cost');
            $table->timestamps();
        });

        Schema::create('landed_cost_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->foreignId('stock_document_line_id')->constrained('stock_document_lines');
            $table->decimal('amount', 18, 4);
            $table->decimal('on_hand_share', 18, 4)->default(0);
            $table->decimal('consumed_share', 18, 4)->default(0);
            $table->decimal('to_wip', 18, 4)->default(0);
            $table->decimal('to_cogs', 18, 4)->default(0);
            $table->decimal('to_other', 18, 4)->default(0);
            $table->decimal('old_unit_cost', 18, 6)->nullable();
            $table->decimal('new_unit_cost', 18, 6)->nullable();
            $table->timestamps();

            $table->unique(['landed_cost_id', 'stock_document_line_id'], 'landed_cost_allocations_cost_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landed_cost_allocations');
        Schema::dropIfExists('landed_cost_charges');
        Schema::dropIfExists('landed_cost_lines');
        Schema::dropIfExists('landed_costs');
    }
};
