<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debit_memos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->foreignId('supplier_id')->constrained();
            // vendor_returns arrives with returns to vendor; the foreign key is added there.
            $table->unsignedBigInteger('vendor_return_id')->nullable()->index();
            $table->foreignId('supplier_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->char('currency', 3)->default('PHP');
            $table->decimal('fx_rate', 18, 6)->default(1);
            $table->decimal('amount', 18, 4);
            $table->decimal('vat_amount', 18, 4)->default(0);
            $table->decimal('total', 18, 4);
            $table->string('status', 20)->default('draft');
            $table->string('reason', 1000);
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('debit_memos');
    }
};
