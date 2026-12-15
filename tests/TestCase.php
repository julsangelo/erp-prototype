<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    /** @var array<string, true> */
    private static array $legacyAccountFixturesInstalled = [];

    protected function setUp(): void
    {
        parent::setUp();

        $connection = app('db')->connection();
        $fixtureKey = $connection->getName().':'.$connection->getDatabaseName();
        if ($connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:') {
            $fixtureKey .= ':'.spl_object_id($connection->getPdo());
        }
        if (isset(self::$legacyAccountFixturesInstalled[$fixtureKey])) {
            return;
        }

        // Legacy account import and backward-compatibility tests simulate a pre-A1-3 database.
        foreach ([
            'inventory_settings' => ['default_accounts' => 'json'],
            'purchasing_settings' => ['default_accounts' => 'json'],
            'item_categories' => [
                'inventory_account' => 'string', 'cogs_account' => 'string', 'grni_account' => 'string',
                'adjustment_account' => 'string', 'loss_account' => 'string', 'wip_account' => 'string',
            ],
            'reason_codes' => ['gl_account' => 'string'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $missing = array_filter($columns, fn (string $type, string $column): bool => ! Schema::hasColumn($table, $column), ARRAY_FILTER_USE_BOTH);
            if ($missing === []) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
                foreach ($missing as $column => $type) {
                    $blueprint->{$type}($column)->nullable();
                }
            });
        }

        self::$legacyAccountFixturesInstalled[$fixtureKey] = true;
    }
}
