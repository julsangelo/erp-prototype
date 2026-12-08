<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->foreignId('supplier_id')->constrained();
            $table->unsignedSmallInteger('revision')->default(1);
            // Revision of an amendment waiting for approval; null when none is pending.
            $table->unsignedSmallInteger('pending_revision')->nullable();
            $table->string('status')->default('draft');
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->foreignId('department_id')->nullable()->constrained();
            $table->foreignId('ship_to_location_id')->nullable()->constrained('locations');
            $table->foreignId('buyer_id')->constrained('users');
            $table->char('currency', 3)->default('PHP');
            $table->decimal('fx_rate', 18, 6)->default(1);
            $table->unsignedSmallInteger('payment_terms_days')->default(30);
            $table->string('match_mode')->default('three_way');
            $table->text('notes')->nullable();
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('vatable_amount', 18, 4)->default(0);
            $table->decimal('zero_rated_amount', 18, 4)->default(0);
            $table->decimal('exempt_amount', 18, 4)->default(0);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->decimal('total', 18, 4)->default(0);
            $table->decimal('ewt_amount', 18, 4)->default(0);
            $table->decimal('net_payable', 18, 4)->default(0);
            $table->string('void_reason', 500)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status', 'order_date']);
            $table->index(['company_id', 'supplier_id']);
        });

        Schema::create('purchase_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->string('line_type');
            $table->foreignId('item_id')->nullable()->constrained();
            $table->string('description');
            $table->string('expense_account', 100)->nullable();
            $table->string('asset_class', 100)->nullable();
            $table->foreignId('deliver_to_location_id')->nullable()->constrained('locations');
            $table->decimal('qty_ordered', 18, 4);
            $table->decimal('qty_received', 18, 4)->default(0);
            $table->decimal('qty_invoiced', 18, 4)->default(0);
            $table->decimal('qty_returned', 18, 4)->default(0);
            $table->foreignId('uom_id')->nullable()->constrained();
            // Free-text unit for lines without an item, e.g. "rolls", "job".
            $table->string('uom_label', 20)->nullable();
            $table->decimal('unit_price', 18, 6);
            $table->decimal('amount', 18, 4);
            $table->string('vat_type')->default('vatable');
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->string('ewt_atc', 10)->nullable();
            $table->decimal('ewt_rate', 7, 4)->nullable();
            $table->decimal('ewt_amount', 18, 4)->default(0);
            $table->date('expected_date')->nullable();
            $table->timestamps();

            $table->index(['purchase_order_id', 'line_no']);
            $table->index('item_id');
        });

        Schema::create('purchase_order_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('revision');
            $table->string('status');
            $table->json('snapshot');
            $table->string('change_note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['purchase_order_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_revisions');
        Schema::dropIfExists('purchase_order_lines');
        Schema::dropIfExists('purchase_orders');
    }
};
