<?php

namespace App\Inventory\Journal;

use App\Inventory\Enums\Feature;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\StockDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;

/**
 * The source document of a journal entry: a non-stock source (source_type/source_id, e.g. a landed cost document or
 * an item's standard cost change), else the stock document, else the production order. Write-downs have none.
 */
class JournalSources
{
    /** @return array{0: string, 1: int|null} morph type and id used to group entries into one GL journal */
    public function groupKey(InventoryJournalEntry $entry): array
    {
        return match (true) {
            $entry->source_type !== null => [$entry->source_type, $entry->source_id],
            $entry->stock_document_id !== null => [JournalService::documentMorph(), $entry->stock_document_id],
            $entry->production_order_id !== null => [JournalService::orderMorph(), $entry->production_order_id],
            default => ['journal_entry', $entry->id],
        };
    }

    /**
     * @param  iterable<InventoryJournalEntry>  $entries
     * @return array<int, array{label: string, href: string|null}> keyed by entry id
     */
    public function labels(iterable $entries): array
    {
        $byType = [];
        $list = [];

        foreach ($entries as $entry) {
            $list[] = $entry;
            [$type, $id] = $this->groupKey($entry);

            if ($id !== null && $type !== 'journal_entry') {
                $byType[$type][$id] = true;
            }
        }

        $names = [];

        foreach ($byType as $type => $ids) {
            $names[$type] = $this->numbers($type, array_keys($ids));
        }

        $manufacturing = InventorySetting::current()->enabled(Feature::Manufacturing);
        $labels = [];

        foreach ($list as $entry) {
            [$type, $id] = $this->groupKey($entry);
            $label = $id !== null ? ($names[$type][$id] ?? null) : null;
            $href = match (true) {
                $type === JournalService::documentMorph() && $id !== null => route('inventory.documents.show', $id),
                $type === JournalService::orderMorph() && $id !== null && $manufacturing => route('manufacturing.orders.show', $id),
                $type === (new Item)->getMorphClass() && $id !== null => route('inventory.items.show', $id),
                default => null,
            };
            $labels[$entry->id] = [
                'label' => $label ?? ($type === 'journal_entry' ? ((string) $entry->memo ?: 'Manual entry') : class_basename($type)." #{$id}"),
                'href' => $href,
            ];
        }

        return $labels;
    }

    public static function accountName(string $code): string
    {
        $name = config("inventory.accounts.{$code}");

        return is_string($name) ? $name : '';
    }

    /**
     * Display numbers of source records: `number` when the table has one, else the SKU (items), else "Type #id".
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function numbers(string $type, array $ids): array
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return [];
        }

        /** @var Model $model */
        $model = new $class;
        $column = match (true) {
            $model instanceof StockDocument, $model instanceof ProductionOrder => 'number',
            $model instanceof Item => 'sku',
            Schema::hasColumn($model->getTable(), 'number') => 'number',
            default => null,
        };

        if ($column === null) {
            return [];
        }

        $prefix = $model instanceof Item ? 'Standard cost ' : '';
        $numbers = [];

        foreach ($model->newQuery()->whereKey($ids)->get([$model->getKeyName(), $column]) as $row) {
            $key = $row->getKey();
            $value = $row->getAttribute($column);

            if (is_numeric($key) && is_scalar($value)) {
                $numbers[(int) $key] = $prefix.$value;
            }
        }

        return $numbers;
    }
}
