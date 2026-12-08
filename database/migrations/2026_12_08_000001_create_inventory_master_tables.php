<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_settings', function (Blueprint $table): void {
            $table->json('default_accounts')->nullable()->after('retention_years');
        });

        Schema::create('uom_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('name');
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('uoms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('category_id')->constrained('uom_categories');
            $table->string('name');
            $table->string('symbol', 20);
            $table->decimal('ratio', 18, 8)->default(1);
            $table->unsignedTinyInteger('rounding_precision')->default(0);
            $table->boolean('is_reference')->default(false);
            $table->string('barcode')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'symbol']);
        });

        Schema::create('item_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('parent_id')->nullable()->constrained('item_categories');
            $table->string('name');
            $table->string('code', 30);
            $table->string('default_costing_method')->nullable();
            $table->string('removal_strategy')->nullable();
            $table->string('default_tracking')->nullable();
            $table->unsignedInteger('shelf_life_days')->nullable();
            $table->string('inventory_account')->nullable();
            $table->string('cogs_account')->nullable();
            $table->string('grni_account')->nullable();
            $table->string('adjustment_account')->nullable();
            $table->string('loss_account')->nullable();
            $table->string('wip_account')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 30);
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('warehouse_id')->nullable()->constrained();
            $table->foreignId('parent_id')->nullable()->constrained('locations');
            $table->string('code', 100);
            $table->string('name');
            $table->string('type');
            $table->boolean('is_bin')->default(false);
            $table->boolean('is_quarantine')->default(false);
            $table->boolean('is_system')->default(false);
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'type']);
        });

        Schema::create('items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('sku', 60);
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type')->default('stockable');
            $table->string('item_class');
            $table->foreignId('category_id')->nullable()->constrained('item_categories');
            $table->foreignId('base_uom_id')->constrained('uoms');
            $table->foreignId('purchase_uom_id')->nullable()->constrained('uoms');
            $table->foreignId('sales_uom_id')->nullable()->constrained('uoms');
            $table->string('tracking')->default('none');
            $table->boolean('has_expiry')->default(false);
            $table->unsignedInteger('shelf_life_days')->nullable();
            $table->unsignedInteger('expiry_alert_days')->nullable();
            $table->string('removal_strategy')->default('fifo');
            $table->string('costing_method')->default('moving_average');
            $table->decimal('standard_cost', 18, 6)->nullable();
            $table->decimal('average_cost', 18, 6)->default(0);
            $table->boolean('is_purchasable')->default(true);
            $table->boolean('is_sellable')->default(false);
            $table->boolean('is_manufactured')->default(false);
            $table->boolean('qc_required')->default(false);
            $table->string('barcode')->nullable();
            $table->string('status')->default('active');
            $table->timestamp('costing_locked_at')->nullable();
            $table->timestamp('base_uom_locked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'sku']);
            $table->index(['company_id', 'item_class']);
        });

        Schema::create('item_uom_conversions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('uom_id')->constrained('uoms');
            $table->decimal('factor_to_base', 18, 8);
            $table->boolean('is_purchase')->default(false);
            $table->boolean('is_sales')->default(false);
            $table->string('barcode')->nullable();
            $table->timestamps();
            $table->unique(['item_id', 'uom_id']);
        });

        Schema::create('reorder_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->decimal('min_qty', 18, 4)->default(0);
            $table->decimal('max_qty', 18, 4)->default(0);
            $table->decimal('multiple', 18, 4)->default(1);
            $table->decimal('safety_stock', 18, 4)->default(0);
            $table->string('replenish_by')->default('purchase');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['item_id', 'warehouse_id']);
        });

        Schema::create('lots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->string('lot_no', 60);
            $table->date('mfg_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('supplier_lot_no')->nullable();
            $table->string('qc_status')->default('released');
            $table->timestamps();
            $table->unique(['item_id', 'lot_no']);
            $table->index(['company_id', 'expiry_date']);
        });

        Schema::create('serials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->string('serial_no', 100);
            $table->foreignId('lot_id')->nullable()->constrained();
            $table->string('status')->default('in_stock');
            $table->timestamps();
            $table->unique(['item_id', 'serial_no']);
        });

        Schema::create('reason_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 20);
            $table->string('name');
            $table->string('affects');
            $table->string('gl_account')->nullable();
            $table->boolean('requires_approval')->default(false);
            $table->json('required_attachments')->nullable();
            $table->boolean('is_system')->default(false);
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reason_codes');
        Schema::dropIfExists('serials');
        Schema::dropIfExists('lots');
        Schema::dropIfExists('reorder_rules');
        Schema::dropIfExists('item_uom_conversions');
        Schema::dropIfExists('items');
        Schema::dropIfExists('locations');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('item_categories');
        Schema::dropIfExists('uoms');
        Schema::dropIfExists('uom_categories');

        Schema::table('inventory_settings', function (Blueprint $table): void {
            $table->dropColumn('default_accounts');
        });
    }
};
