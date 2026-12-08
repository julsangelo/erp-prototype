<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 – manufacturing: work centers, BOMs (lines, operations, by-products), production orders
 * (materials, operations, outputs) and stock reservations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_centers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 30);
            $table->string('name');
            $table->decimal('cost_per_hour', 18, 4)->default(0);
            $table->decimal('overhead_per_hour', 18, 4)->default(0);
            $table->decimal('capacity_hours_per_day', 8, 2)->default(8);
            $table->decimal('efficiency_pct', 5, 2)->default(100);
            $table->string('status')->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('boms', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 60);
            $table->foreignId('item_id')->constrained();
            $table->unsignedInteger('version');
            $table->string('status')->default('draft');
            $table->decimal('output_qty', 18, 4);
            $table->foreignId('output_uom_id')->constrained('uoms');
            $table->date('effective_from')->nullable();
            $table->text('notes')->nullable();
            $table->string('change_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->unique(['item_id', 'version']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('bom_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bom_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('component_item_id')->constrained('items');
            $table->decimal('qty', 18, 4);
            $table->foreignId('uom_id')->constrained('uoms');
            $table->decimal('qty_base', 18, 4);
            $table->decimal('scrap_pct', 5, 2)->default(0);
            $table->string('consumption')->default('manual');
            $table->boolean('is_phantom')->default(false);
            $table->timestamps();
        });

        Schema::create('bom_outputs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bom_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            $table->decimal('qty', 18, 4);
            $table->foreignId('uom_id')->constrained('uoms');
            $table->decimal('qty_base', 18, 4);
            $table->decimal('cost_share_nrv', 18, 6)->default(0);
            $table->timestamps();
        });

        Schema::create('bom_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bom_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->foreignId('work_center_id')->constrained();
            $table->decimal('hours_per_batch', 10, 4);
            $table->timestamps();
        });

        Schema::create('production_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 40);
            $table->foreignId('parent_id')->nullable()->constrained('production_orders');
            $table->foreignId('item_id')->constrained();
            $table->foreignId('bom_id')->constrained();
            $table->json('bom_snapshot')->nullable();
            $table->decimal('planned_qty', 18, 4);
            $table->decimal('produced_qty', 18, 4)->default(0);
            $table->decimal('scrapped_qty', 18, 4)->default(0);
            $table->foreignId('uom_id')->constrained('uoms');
            $table->foreignId('source_location_id')->constrained('locations');
            $table->foreignId('output_location_id')->constrained('locations');
            $table->foreignId('wip_location_id')->constrained('locations');
            $table->date('planned_date');
            $table->string('status')->default('draft');
            $table->timestamp('released_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->decimal('material_cost', 18, 4)->default(0);
            $table->decimal('labour_cost', 18, 4)->default(0);
            $table->decimal('overhead_cost', 18, 4)->default(0);
            $table->decimal('output_value', 18, 4)->default(0);
            $table->decimal('abnormal_scrap_value', 18, 4)->default(0);
            $table->decimal('variance', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('production_order_materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('item_id')->constrained();
            $table->string('consumption')->default('manual');
            $table->decimal('qty_per_unit', 18, 8);
            $table->decimal('required_qty', 18, 4);
            $table->decimal('reserved_qty', 18, 4)->default(0);
            $table->decimal('issued_qty', 18, 4)->default(0);
            $table->decimal('returned_qty', 18, 4)->default(0);
            $table->decimal('backflushed_qty', 18, 4)->default(0);
            $table->decimal('issued_value', 18, 4)->default(0);
            $table->decimal('returned_value', 18, 4)->default(0);
            $table->decimal('backflushed_value', 18, 4)->default(0);
            $table->foreignId('child_order_id')->nullable()->constrained('production_orders');
            $table->timestamps();
        });

        Schema::create('production_order_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_order_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->foreignId('work_center_id')->constrained();
            $table->decimal('planned_hours', 10, 4)->default(0);
            $table->decimal('actual_hours', 10, 4)->default(0);
            $table->decimal('applied_hours', 10, 4)->default(0);
            $table->decimal('applied_labour', 18, 4)->default(0);
            $table->decimal('applied_overhead', 18, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('production_outputs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_order_id')->constrained()->cascadeOnDelete();
            $table->decimal('good_qty', 18, 4)->default(0);
            $table->decimal('scrap_qty', 18, 4)->default(0);
            $table->string('scrap_kind')->default('normal');
            $table->foreignId('lot_id')->nullable()->constrained();
            $table->foreignId('document_id')->nullable()->constrained('stock_documents');
            $table->foreignId('backflush_document_id')->nullable()->constrained('stock_documents');
            $table->decimal('unit_cost', 18, 6)->default(0);
            $table->decimal('value', 18, 4)->default(0);
            $table->decimal('scrap_value', 18, 4)->default(0);
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('location_id')->constrained('locations');
            $table->foreignId('lot_id')->nullable()->constrained();
            $table->unsignedBigInteger('lot_key')->default(0);
            $table->decimal('qty', 18, 4);
            $table->morphs('source');
            $table->string('status')->default('open');
            $table->timestamps();
            $table->index(['item_id', 'location_id', 'lot_key', 'status']);
        });

        // Journals that have no stock move (applied labour/overhead, abnormal scrap, production variance).
        // stock_document_id is already nullable (2026_12_09_000001, write-down journals).
        Schema::table('inventory_journal_entries', function (Blueprint $table): void {
            $table->foreignId('production_order_id')->nullable()->after('stock_move_id')->constrained('production_orders');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_journal_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('production_order_id');
        });

        Schema::dropIfExists('reservations');
        Schema::dropIfExists('production_outputs');
        Schema::dropIfExists('production_order_operations');
        Schema::dropIfExists('production_order_materials');
        Schema::dropIfExists('production_orders');
        Schema::dropIfExists('bom_operations');
        Schema::dropIfExists('bom_outputs');
        Schema::dropIfExists('bom_lines');
        Schema::dropIfExists('boms');
        Schema::dropIfExists('work_centers');
    }
};
