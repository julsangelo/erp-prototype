<?php

namespace Tests;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

trait LegacyAccountColumnsDatabase
{
    use LazilyRefreshDatabase {
        beginDatabaseTransaction as private beginDatabaseTransactionWithRefresh;
    }

    protected function beginDatabaseTransaction(): void
    {
        // MySQL commits DDL, so install the legacy test schema before the refresh transaction starts.
        $this->installLegacyAccountColumns();
        $this->beginDatabaseTransactionWithRefresh();
    }
}
