<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, list<string>> */
    private array $legacy = [
        'inventory_settings' => ['default_accounts'],
        'purchasing_settings' => ['default_accounts'],
        'item_categories' => ['inventory_account', 'cogs_account', 'grni_account', 'adjustment_account', 'loss_account', 'wip_account'],
        'reason_codes' => ['gl_account'],
    ];

    public function up(): void
    {
        Schema::create('legacy_account_archives', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('source_table', 64);
            $table->unsignedBigInteger('source_id');
            $table->json('snapshot');
            $table->timestamps();
            $table->unique(['source_table', 'source_id'], 'legacy_account_archive_source_unique');
        });

        foreach ($this->legacy as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $present = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column)));
            if ($present === []) {
                continue;
            }
            DB::table($table)->orderBy('id')->chunkById(500, function ($rows) use ($table, $present): void {
                foreach ($rows as $row) {
                    $snapshot = [];
                    foreach ($present as $column) {
                        $value = $row->{$column};
                        if ($column === 'default_accounts' && is_string($value)) {
                            $value = json_decode($value, true) ?? $value;
                        }
                        $snapshot[$column] = $value;
                    }
                    DB::table('legacy_account_archives')->insert([
                        'company_id' => $row->company_id,
                        'source_table' => $table,
                        'source_id' => $row->id,
                        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            });
        }

        foreach ($this->legacy as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $present = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column)));
            if ($present !== []) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($present));
            }
        }

        Schema::table('gl_journals', function (Blueprint $table): void {
            $table->string('number', 40)->nullable()->after('source_type');
            $table->unique(['company_id', 'number'], 'gl_journals_company_number_unique');
        });
    }

    public function down(): void
    {
        // The unique index is the only remaining index that can support the company FK on MySQL.
        Schema::table('gl_journals', function (Blueprint $table): void {
            $table->index('company_id', 'gl_journals_company_id_index');
        });

        Schema::table('gl_journals', function (Blueprint $table): void {
            $table->dropUnique('gl_journals_company_number_unique');
            $table->dropColumn('number');
        });

        foreach ($this->legacy as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $missing = array_values(array_filter($columns, fn (string $column): bool => ! Schema::hasColumn($table, $column)));
            if ($missing === []) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
                foreach ($missing as $column) {
                    if ($column === 'default_accounts') {
                        $blueprint->json($column)->nullable();
                    } else {
                        $blueprint->string($column)->nullable();
                    }
                }
            });
        }

        foreach (DB::table('legacy_account_archives')->orderBy('id')->get() as $archive) {
            if (! Schema::hasTable($archive->source_table)) {
                continue;
            }
            $snapshot = json_decode((string) $archive->snapshot, true);
            if (! is_array($snapshot)) {
                continue;
            }
            if (array_key_exists('default_accounts', $snapshot) && is_array($snapshot['default_accounts'])) {
                $snapshot['default_accounts'] = json_encode($snapshot['default_accounts'], JSON_THROW_ON_ERROR);
            }
            DB::table($archive->source_table)->where('id', $archive->source_id)->update($snapshot);
        }

        Schema::dropIfExists('legacy_account_archives');
    }
};
