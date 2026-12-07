<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * Query builder for append-only tables: inserts are allowed, every rewrite or removal throws.
 *
 * Model events do not fire for query-builder writes (`ActivityLog::query()->update()`), so the
 * guard also lives here. It cannot stop raw `DB::table()` calls; use database triggers or revoked
 * grants for that.
 */
class AppendOnlyQueryBuilder extends Builder
{
    public function update(array $values): never
    {
        throw $this->refuse('changed');
    }

    /** @param  array<string, mixed>  $values */
    public function updateFrom(array $values): never
    {
        throw $this->refuse('changed');
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): never
    {
        throw $this->refuse('changed');
    }

    public function delete($id = null): never
    {
        throw $this->refuse('deleted');
    }

    public function truncate(): never
    {
        throw $this->refuse('deleted');
    }

    private function refuse(string $action): LogicException
    {
        return new LogicException("Append-only rows cannot be {$action}.");
    }
}
