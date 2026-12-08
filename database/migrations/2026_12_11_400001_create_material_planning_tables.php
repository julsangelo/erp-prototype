<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4B – material planning (MRP-lite): item planning fields and low-level code, demand forecasts,
 * planning runs, planned orders (incl. exception messages for existing supply) and the weekly bucket grid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $table): void {
            $table->unsignedSmallInteger('low_level_code')->default(0);
            $table->unsignedInteger('lead_time_days')->default(0);
            $table->decimal('safety_stock', 18, 4)->default(0);
            $table->string('lot_sizing')->default('lot_for_lot');
            $table->decimal('lot_size', 18, 4)->nullable();
            $table->decimal('moq', 18, 4)->nullable();
            $table->decimal('order_multiple', 18, 4)->nullable();
        });

        Schema::create('demand_forecasts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->date('week_start');
            $table->decimal('qty', 18, 4);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['item_id', 'week_start']);
            $table->index(['company_id', 'week_start']);
        });

        Schema::create('mrp_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->unsignedTinyInteger('horizon_weeks');
            $table->string('demand_source');
            $table->foreignId('warehouse_id')->constrained();
            $table->date('start_week');
            $table->string('status')->default('completed');
            $table->foreignId('run_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('run_at');
            $table->json('stats')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'run_at']);
        });

        Schema::create('mrp_planned_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('run_id')->constrained('mrp_runs');
            $table->foreignId('item_id')->constrained();
            $table->string('type');
            $table->decimal('qty', 18, 4);
            $table->foreignId('uom_id')->constrained('uoms');
            $table->date('release_date')->nullable();
            $table->date('due_date');
            $table->string('exception')->nullable();
            $table->string('exception_note')->nullable();
            $table->unsignedSmallInteger('level')->default(0);
            // Set on exception rows about EXISTING supply (cancel / reschedule); such rows are never firmed.
            $table->string('supply_type')->nullable();
            $table->unsignedBigInteger('supply_id')->nullable();
            $table->string('firmed_as_type')->nullable();
            $table->unsignedBigInteger('firmed_as_id')->nullable();
            $table->foreignId('firmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('firmed_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'firmed_at']);
            $table->index(['run_id', 'type']);
        });

        Schema::create('mrp_buckets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('mrp_runs')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            $table->unsignedSmallInteger('level')->default(0);
            $table->date('week_start');
            $table->decimal('gross', 18, 4)->default(0);
            $table->decimal('scheduled_receipts', 18, 4)->default(0);
            $table->decimal('projected_on_hand', 18, 4)->default(0);
            $table->decimal('net', 18, 4)->default(0);
            $table->decimal('planned_receipt', 18, 4)->default(0);
            $table->decimal('planned_release', 18, 4)->default(0);
            $table->unique(['run_id', 'item_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mrp_buckets');
        Schema::dropIfExists('mrp_planned_orders');
        Schema::dropIfExists('mrp_runs');
        Schema::dropIfExists('demand_forecasts');

        Schema::table('items', function (Blueprint $table): void {
            $table->dropColumn(['low_level_code', 'lead_time_days', 'safety_stock', 'lot_sizing', 'lot_size', 'moq', 'order_multiple']);
        });
    }
};
