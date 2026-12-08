<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('prefix', 10);
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();
            $table->unique(['company_id', 'prefix', 'year']);
        });

        Schema::create('stock_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('doc_type');
            $table->string('number', 40);
            $table->string('status')->default('draft');
            $table->date('posting_date');
            $table->string('reference')->nullable();
            $table->string('partner_name')->nullable();
            $table->foreignId('reason_code_id')->nullable()->constrained();
            $table->foreignId('from_location_id')->nullable()->constrained('locations');
            $table->foreignId('to_location_id')->nullable()->constrained('locations');
            $table->nullableMorphs('source');
            $table->foreignId('reversal_of_id')->nullable()->constrained('stock_documents');
            $table->foreignId('reversed_by_id')->nullable()->constrained('stock_documents');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'doc_type']);
        });

        Schema::create('stock_document_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained('stock_documents')->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('item_id')->constrained();
            $table->decimal('qty', 18, 4);
            $table->foreignId('uom_id')->constrained('uoms');
            $table->decimal('qty_base', 18, 4);
            $table->foreignId('from_location_id')->nullable()->constrained('locations');
            $table->foreignId('to_location_id')->nullable()->constrained('locations');
            $table->foreignId('lot_id')->nullable()->constrained();
            $table->string('lot_no', 60)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('serial_no', 100)->nullable();
            $table->decimal('unit_cost', 18, 6)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_moves', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('lot_id')->nullable()->constrained();
            $table->foreignId('serial_id')->nullable()->constrained();
            $table->foreignId('from_location_id')->constrained('locations');
            $table->foreignId('to_location_id')->constrained('locations');
            $table->decimal('qty_base', 18, 4);
            $table->decimal('unit_cost', 18, 6)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->date('posted_at');
            $table->foreignId('document_id')->constrained('stock_documents');
            $table->foreignId('document_line_id')->nullable()->constrained('stock_document_lines');
            $table->foreignId('reversal_of_id')->nullable()->constrained('stock_moves');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['item_id', 'posted_at']);
            $table->index(['company_id', 'posted_at']);
        });

        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('location_id')->constrained('locations');
            $table->foreignId('lot_id')->nullable()->constrained();
            $table->unsignedBigInteger('lot_key')->default(0);
            $table->decimal('qty_on_hand', 18, 4)->default(0);
            $table->decimal('qty_reserved', 18, 4)->default(0);
            $table->decimal('value', 18, 4)->default(0);
            $table->timestamps();
            $table->unique(['item_id', 'location_id', 'lot_key']);
            $table->index(['company_id', 'location_id']);
        });

        Schema::create('item_valuations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->unique()->constrained();
            $table->decimal('qty_on_hand', 18, 4)->default(0);
            $table->decimal('total_value', 18, 4)->default(0);
            $table->decimal('average_cost', 18, 6)->default(0);
            $table->timestamps();
        });

        Schema::create('cost_layers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('stock_move_id')->constrained();
            $table->decimal('qty_remaining', 18, 4);
            $table->decimal('unit_cost', 18, 6);
            $table->timestamps();
            $table->index(['item_id', 'qty_remaining']);
        });

        Schema::create('inventory_journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('stock_document_id')->constrained('stock_documents');
            $table->foreignId('stock_move_id')->nullable()->constrained();
            $table->date('entry_date');
            $table->string('debit_account', 30);
            $table->string('credit_account', 30);
            $table->decimal('amount', 18, 4);
            $table->string('memo')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
            $table->index(['company_id', 'status']);
        });

        Schema::create('posting_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('idempotency_key', 100)->unique();
            $table->foreignId('stock_document_id')->constrained('stock_documents');
            $table->string('action');
            $table->foreignId('result_document_id')->constrained('stock_documents');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('opening_balance_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('file_name');
            $table->date('balance_date');
            $table->foreignId('warehouse_id')->constrained();
            $table->string('counter_account', 30)->default('3900');
            $table->string('status')->default('uploaded');
            $table->json('stats')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('stock_documents');
            $table->timestamps();
        });

        Schema::create('opening_balance_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_id')->constrained('opening_balance_imports')->cascadeOnDelete();
            $table->unsignedInteger('row_no');
            $table->string('sku')->nullable();
            $table->string('location_code')->nullable();
            $table->string('lot_no')->nullable();
            $table->string('expiry_date')->nullable();
            $table->string('qty')->nullable();
            $table->string('uom')->nullable();
            $table->string('unit_cost')->nullable();
            $table->foreignId('item_id')->nullable()->constrained();
            $table->foreignId('location_id')->nullable()->constrained('locations');
            $table->json('issues')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balance_import_rows');
        Schema::dropIfExists('opening_balance_imports');
        Schema::dropIfExists('posting_requests');
        Schema::dropIfExists('inventory_journal_entries');
        Schema::dropIfExists('cost_layers');
        Schema::dropIfExists('item_valuations');
        Schema::dropIfExists('stock_balances');
        Schema::dropIfExists('stock_moves');
        Schema::dropIfExists('stock_document_lines');
        Schema::dropIfExists('stock_documents');
        Schema::dropIfExists('document_sequences');
    }
};
