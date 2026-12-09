<?php

namespace App\Inventory\Journal;

use App\Accounting\AccountingSources;
use App\Inventory\Enums\Feature;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\GlAccount;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\LandedCost;
use App\Models\ProductionOrder;
use App\Models\PurchaseJournalEntry;
use App\Models\StockDocument;
use App\Models\SupplierInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Route;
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

    /**
     * Label and link of source documents of any pair table (a GL journal's source_type and source_id): stock
     * documents, production orders, items, purchasing documents and registered accounting sources.
     *
     * @param  iterable<array{0: string, 1: int|null}>  $sources  [type, id] pairs
     * @return array<string, array{label: string, href: string|null}> keyed "type#id"
     */
    public function sourceLinks(iterable $sources): array
    {
        $byType = [];

        foreach ($sources as [$type, $id]) {
            if ($id !== null) {
                $byType[$type][$id] = true;
            }
        }

        $manufacturing = InventorySetting::current()->enabled(Feature::Manufacturing);
        $links = [];

        foreach ($byType as $type => $ids) {
            $ids = array_map('intval', array_keys($ids));

            if (AccountingSources::has($type)) {
                $links = [...$links, ...AccountingSources::describe(array_map(fn (int $id): array => [$type, $id], $ids))];

                continue;
            }

            $numbers = $this->numbers($type, $ids);
            $class = Relation::getMorphedModel($type) ?? $type;
            $route = match ($class) {
                StockDocument::class => 'inventory.documents.show',
                ProductionOrder::class => $manufacturing ? 'manufacturing.orders.show' : null,
                Item::class => 'inventory.items.show',
                SupplierInvoice::class => 'purchasing.invoices.show',
                DebitMemo::class => 'purchasing.debit-memos.show',
                LandedCost::class => 'purchasing.landed-costs.show',
                default => null,
            };

            foreach ($ids as $id) {
                $links["{$type}#{$id}"] = [
                    'label' => $numbers[$id] ?? (class_exists($class) ? class_basename($class) : $type)." #{$id}",
                    'href' => $route !== null && Route::has($route) ? route($route, $id) : null,
                ];
            }
        }

        return $links;
    }

    /** Name of a code in the chart of accounts, or '' when the code is not in it. */
    public static function accountName(string $code): string
    {
        return (new self)->accountNames([$code])[$code] ?? '';
    }

    /**
     * Chart names of the codes (one query); codes not in the chart are left out.
     *
     * @param  iterable<string>  $codes
     * @return array<string, string>
     */
    public function accountNames(iterable $codes): array
    {
        $list = [];

        foreach ($codes as $code) {
            $list[(string) $code] = true;
        }

        if ($list === []) {
            return [];
        }

        $names = [];

        foreach (GlAccount::query()->where('company_id', Company::current()->id)->whereIn('code', array_map('strval', array_keys($list)))->get(['code', 'name']) as $account) {
            $names[$account->code] = $account->name;
        }

        return $names;
    }

    /**
     * Source labels of purchasing journal entries: the document number and, for documents with a page, a link.
     *
     * @param  iterable<PurchaseJournalEntry>  $entries
     * @return array<int, array{label: string, href: string|null}> keyed by entry id
     */
    public function purchaseLabels(iterable $entries): array
    {
        $labels = [];

        foreach ($entries as $entry) {
            $source = $entry->source;
            $number = $source?->getAttribute('number');
            $route = match (true) {
                $source instanceof SupplierInvoice => 'purchasing.invoices.show',
                $source instanceof DebitMemo => 'purchasing.debit-memos.show',
                $source instanceof LandedCost => 'purchasing.landed-costs.show',
                default => null,
            };
            $labels[$entry->id] = [
                'label' => is_scalar($number) && (string) $number !== '' ? (string) $number : class_basename($entry->source_type)." #{$entry->source_id}",
                'href' => $route !== null && Route::has($route) ? route($route, $source) : null,
            ];
        }

        return $labels;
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
