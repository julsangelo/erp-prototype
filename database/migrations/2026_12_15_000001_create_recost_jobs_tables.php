<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recost jobs (RC-1: log, manual job and preview only; nothing is posted).
 *
 * One open job per item: recost_job_items.open_item_key holds the item id while the job item is open and NULL
 * otherwise, under a unique index. That works on SQLite and MySQL alike (MySQL has no partial indexes, and a
 * unique index allows any number of NULLs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_settings', function (Blueprint $table): void {
            $table->string('recost_mode', 20)->default('queue')->after('retention_years');
            $table->unsignedSmallInteger('recost_horizon_days')->default(90)->after('recost_mode');
        });

        // Services companies (the profile lives in Purchasing settings) start with recosting off.
        if (Schema::hasTable('purchasing_settings')) {
            $services = DB::table('purchasing_settings')->where('business_profile', 'services')->pluck('company_id')->all();

            if ($services !== []) {
                DB::table('inventory_settings')->whereIn('company_id', $services)->update(['recost_mode' => 'off']);
            }
        }

        Schema::create('recost_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->string('status', 20)->default('queued');
            $table->string('trigger', 20)->default('manual');
            $table->foreignId('trigger_document_id')->nullable()->constrained('stock_documents')->nullOnDelete();
            $table->date('from_date');
            $table->foreignId('maker_id')->constrained('users');
            $table->unsignedBigInteger('move_watermark')->nullable();
            $table->decimal('value_difference', 18, 4)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestamp('previewed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            // RC-2 (posting with maker-checker).
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->string('idempotency_key', 100)->nullable()->unique();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('recost_job_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_id')->constrained('recost_jobs')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            $table->date('from_date');
            $table->decimal('qty_on_hand', 18, 4)->nullable();
            $table->decimal('old_average', 18, 6)->nullable();
            $table->decimal('new_average', 18, 6)->nullable();
            $table->decimal('old_value', 18, 4)->nullable();
            $table->decimal('new_value', 18, 4)->nullable();
            $table->unsignedInteger('moves_replayed')->default(0);
            $table->string('skip_reason')->nullable();
            $table->boolean('open')->default(true);
            $table->unsignedBigInteger('open_item_key')->nullable()->unique();
            $table->timestamps();
            $table->unique(['job_id', 'item_id']);
        });

        Schema::create('recost_job_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('job_id')->constrained('recost_jobs')->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            // Null on the rounding residual line of an item.
            $table->foreignId('stock_move_id')->nullable()->constrained('stock_moves');
            $table->date('move_date');
            $table->decimal('qty', 18, 4)->default(0);
            $table->decimal('old_unit_cost', 18, 6)->default(0);
            $table->decimal('new_unit_cost', 18, 6)->default(0);
            $table->decimal('difference', 18, 4);
            $table->string('debit_account', 30);
            $table->string('credit_account', 30);
            $table->date('entry_date');
            $table->boolean('frozen')->default(false);
            $table->foreignId('production_order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['job_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recost_job_lines');
        Schema::dropIfExists('recost_job_items');
        Schema::dropIfExists('recost_jobs');

        Schema::table('inventory_settings', function (Blueprint $table): void {
            $table->dropColumn(['recost_mode', 'recost_horizon_days']);
        });
    }
};
