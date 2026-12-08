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

    /** @var array{0: string, 1: string}|null column and value a row must still have to be updated (final rows stay put) */
    private ?array $updatableWhile = null;

    /**
     * @param  list<string>  $columns
     * @param  array{0: string, 1: string}|null  $onlyWhile  e.g. ['status', 'pending']: rows past that state are never touched
     */
    public function allowUpdatesOf(array $columns, ?array $onlyWhile = null): static
    {
        $this->updatable = $columns;
        $this->updatableWhile = $onlyWhile;

        return $this;
    }

    public function update(array $values): int
    {
        // Eloquent qualifies the timestamp column ("table.updated_at").
        $columns = array_map(fn (int|string $column): string => str_contains((string) $column, '.') ? substr((string) $column, strrpos((string) $column, '.') + 1) : (string) $column, array_keys($values));

        if ($this->updatable === [] || array_diff($columns, $this->updatable) !== []) {
            throw $this->refuse('changed');
        }

        if ($this->updatableWhile !== null) {
            $this->where($this->updatableWhile[0], $this->updatableWhile[1]);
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
