<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->foreignId('supplier_id')->constrained();
            // The supplier's own invoice number; unique per supplier among invoices that are not voided (checked in the service).
            $table->string('supplier_invoice_no', 60);
            $table->date('invoice_date');
            $table->date('due_date');
            $table->char('currency', 3)->default('PHP');
            $table->decimal('fx_rate', 18, 6)->default(1);
            $table->string('status', 20)->default('draft');
            $table->string('match_mode', 20);
            $table->string('exception_type', 20)->nullable();
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->decimal('ewt_amount', 18, 4)->default(0);
            $table->decimal('total', 18, 4)->default(0);
            $table->decimal('net_payable', 18, 4)->default(0);
            $table->string('notes', 1000)->nullable();
            $table->string('hold_reason', 500)->nullable();
            $table->string('resolution', 30)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status', 'invoice_date']);
            $table->index(['supplier_id', 'supplier_invoice_no']);
        });

        Schema::create('supplier_invoice_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('purchase_order_line_id')->constrained();
            $table->decimal('qty', 18, 4);
            $table->decimal('unit_price', 18, 6);
            // qty × unit_price; gross when purchasing settings say prices include VAT.
            $table->decimal('amount', 18, 4);
            // VAT-exclusive amount: the EWT tax base.
            $table->decimal('net_amount', 18, 4);
            $table->string('vat_type', 20);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->string('ewt_atc', 10)->nullable();
            $table->decimal('ewt_rate', 7, 4)->nullable();
            $table->decimal('ewt_amount', 18, 4)->default(0);
            $table->decimal('variance_amount', 18, 4)->default(0);
            $table->string('match_status', 20)->nullable();
            // What the supplier billed, kept when "pay at PO price" rewrites qty and price.
            $table->decimal('billed_qty', 18, 4)->nullable();
            $table->decimal('billed_unit_price', 18, 6)->nullable();
            $table->timestamps();

            $table->index('purchase_order_line_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_lines');
        Schema::dropIfExists('supplier_invoices');
    }
};
