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
    /** @var list<string> columns that may still change (e.g. a workflow status), never amounts or links */
    private array $updatable = [];

    /** @param  list<string>  $columns */
    public function allowUpdatesOf(array $columns): static
    {
        $this->updatable = $columns;

        return $this;
    }

    public function update(array $values): int
    {
        // Eloquent qualifies the timestamp column ("table.updated_at").
        $columns = array_map(fn (int|string $column): string => str_contains((string) $column, '.') ? substr((string) $column, strrpos((string) $column, '.') + 1) : (string) $column, array_keys($values));

        if ($this->updatable === [] || array_diff($columns, $this->updatable) !== []) {
            throw $this->refuse('changed');
        }

        return parent::update($values);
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
