<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P4 drop-ship, phase B: "Mark billed" on a confirmed delivery (accounting books Dr COGS / Cr drop-ship
 * clearing by manual journal once the customer is invoiced) and the confirm form's idempotency key, so a double
 * submit returns the first confirmation instead of posting a second DS document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dropship_confirmations', function (Blueprint $table): void {
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamp('billed_at')->nullable();
            $table->foreignId('billed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('billed_reference', 100)->nullable();
            $table->unique(['company_id', 'idempotency_key'], 'dropship_conf_idem_unique');
            $table->index(['company_id', 'billed_at'], 'dropship_conf_billed_idx');
        });
    }

    public function down(): void
    {
        Schema::table('dropship_confirmations', function (Blueprint $table): void {
            // MySQL drops its implicit company_id foreign-key index once a composite index starting with
            // company_id exists, so give the foreign key a plain index before dropping the composites.
            $table->index('company_id', 'dropship_conf_company_idx');
            $table->dropUnique('dropship_conf_idem_unique');
            $table->dropIndex('dropship_conf_billed_idx');
            $table->dropConstrainedForeignId('billed_by');
            $table->dropColumn(['idempotency_key', 'billed_at', 'billed_reference']);
        });
    }
};
