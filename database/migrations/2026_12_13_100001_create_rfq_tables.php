<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P3 sourcing: requests for quotation, the suppliers invited (quotes) and their prices per line,
 * plus the quote a purchase order was awarded from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rfqs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->foreignId('request_id')->nullable()->constrained('purchase_requests')->nullOnDelete();
            $table->string('status', 20)->default('draft');
            $table->date('reply_by')->nullable();
            $table->string('currency', 3)->default('PHP');
            $table->text('notes')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('awarded_at')->nullable();
            $table->unsignedBigInteger('awarded_quote_id')->nullable();
            $table->foreignId('awarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('rfq_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rfq_id')->constrained('rfqs')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('items');
            $table->string('description', 255)->nullable();
            $table->decimal('qty', 18, 4);
            $table->foreignId('uom_id')->constrained('uoms');
            $table->foreignId('request_line_id')->nullable()->constrained('purchase_request_lines')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('rfq_quotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rfq_id')->constrained('rfqs')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->string('status', 20)->default('invited');
            $table->string('currency', 3)->default('PHP');
            $table->decimal('fx_rate', 18, 6)->default(1);
            $table->unsignedInteger('lead_time_days')->nullable();
            $table->unsignedInteger('payment_terms_days')->nullable();
            $table->date('valid_until')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->timestamps();

            $table->unique(['rfq_id', 'supplier_id']);
        });

        Schema::create('rfq_quote_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quote_id')->constrained('rfq_quotes')->cascadeOnDelete();
            $table->foreignId('rfq_line_id')->constrained('rfq_lines')->cascadeOnDelete();
            $table->decimal('unit_price', 18, 6)->nullable();
            $table->decimal('min_qty', 18, 4)->nullable();
            $table->timestamps();

            $table->unique(['quote_id', 'rfq_line_id']);
        });

        Schema::table('rfqs', function (Blueprint $table): void {
            $table->foreign('awarded_quote_id')->references('id')->on('rfq_quotes')->nullOnDelete();
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->foreignId('rfq_quote_id')->nullable()->constrained('rfq_quotes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rfq_quote_id');
        });
        Schema::table('rfqs', function (Blueprint $table): void {
            $table->dropForeign(['awarded_quote_id']);
        });
        Schema::dropIfExists('rfq_quote_lines');
        Schema::dropIfExists('rfq_quotes');
        Schema::dropIfExists('rfq_lines');
        Schema::dropIfExists('rfqs');
    }
};
