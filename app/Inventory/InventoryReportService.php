<?php

namespace App\Inventory;

use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Enums\LocationType;
use App\Inventory\Exceptions\StockRuleException;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemNrvEstimate;
use App\Models\ProductionOrder;
use App\Models\StockMove;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Read models of the inventory reports, all built from posted stock moves (never from balances), so any
 * past date can be reported: stock valuation as of a date, the BIR inventory list and the inventory book.
 * Work in process (production orders, GL 1160) comes from the WIP journals of each order.
 */
class InventoryReportService
{
    /** Contra-inventory account credited by NRV write-downs. */
    public const string ALLOWANCE_ACCOUNT = '1149';

    /** Inventory GL accounts reconciled on the valuation report. */
    public const array INVENTORY_ACCOUNTS = ['1140', '1150', '1160'];

    /** Stock-holding location types: internal, transit and subcontractor (owned stock held at a supplier). */
    private const array HOLDING = [LocationType::Internal->value, LocationType::Transit->value, LocationType::Subcontractor->value];

    /**
     * Quantity and value per item as of the end of $asOf (moves posted up to and including that date).
     * $types narrows the stock-holding location types (default: internal, transit and subcontractor).
     *
     * @param  list<string>|null  $types
     * @return array<int, array{qty: BigDecimal, value: BigDecimal}>
     */
    public function stockAsOf(string $asOf, ?int $warehouseId = null, ?array $types = null): array
    {
        $result = [];

        foreach (['to_location_id' => 1, 'from_location_id' => -1] as $column => $sign) {
            $rows = DB::table('stock_moves')
                ->join('locations', 'locations.id', '=', "stock_moves.{$column}")
                ->where('stock_moves.company_id', Company::current()->id)
                ->whereDate('stock_moves.posted_at', '<=', $asOf)
                ->whereIn('locations.type', $types ?? self::HOLDING)
                ->when($warehouseId !== null, fn (QueryBuilder $query) => $query->where('locations.warehouse_id', $warehouseId))
                ->groupBy('stock_moves.item_id')
                ->selectRaw('stock_moves.item_id, SUM(stock_moves.qty_base) as qty, SUM(stock_moves.total_cost) as value')
                ->get();

            foreach ($rows as $row) {
                $itemId = (int) $row->item_id;
                $current = $result[$itemId] ?? ['qty' => BigDecimal::zero(), 'value' => BigDecimal::zero()];
                $qty = BigDecimal::of((string) $row->qty);
                $value = BigDecimal::of((string) $row->value);
                $result[$itemId] = [
                    'qty' => $sign > 0 ? $current['qty']->plus($qty) : $current['qty']->minus($qty),
                    'value' => $sign > 0 ? $current['value']->plus($value) : $current['value']->minus($value),
                ];
            }
        }

        return $result;
    }

    /**
     * @return array{
     *     total: BigDecimal,
     *     item_count: int,
     *     groups: list<array{label: string, costing: string, items: int, value: BigDecimal}>,
     *     gl_balance: BigDecimal,
     *     pending_entries: int,
     *     allowance: BigDecimal,
     *     nrv_rows: list<array{item: Item, qty: BigDecimal, unit_cost: BigDecimal, nrv: BigDecimal|null, write_down: BigDecimal}>,
     *     write_down_needed: BigDecimal,
     *     slow_value: BigDecimal,
     *     slow_count: int,
     *     wip: BigDecimal,
     *     wip_orders: int
     * }
     */
    public function valuation(string $asOf, ?int $warehouseId, string $groupBy): array
    {
        $stock = array_filter($this->stockAsOf($asOf, $warehouseId), fn (array $row): bool => ! $row['qty']->isZero() || ! $row['value']->isZero());
        $items = Item::query()->with(['category', 'baseUom'])->whereIn('id', array_keys($stock))->orderBy('sku')->get()->keyBy('id');
        $estimates = ItemNrvEstimate::query()->whereIn('item_id', array_keys($stock))->pluck('nrv_per_unit', 'item_id');
        $total = BigDecimal::zero();
        $groups = [];
        $nrvRows = [];
        $required = BigDecimal::zero();

        foreach ($stock as $itemId => $row) {
            $item = $items->get($itemId);

            if ($item === null) {
                continue;
            }

            $total = $total->plus($row['value']);
            $label = $groupBy === 'class' ? $item->item_class->label() : ($item->category->name ?? 'Uncategorised');
            $groups[$label] ??= ['label' => $label, 'costing' => $item->costing_method->label(), 'items' => 0, 'value' => BigDecimal::zero()];
            $groups[$label]['items']++;
            $groups[$label]['value'] = $groups[$label]['value']->plus($row['value']);

            if ($row['qty']->isPositive()) {
                $unit = $row['value']->dividedBy($row['qty'], 6, RoundingMode::HalfUp);
                $estimate = $estimates->get($itemId);
                $nrv = $estimate === null ? null : BigDecimal::of((string) $estimate);
                $writeDown = $nrv !== null && $nrv->isLessThan($unit) ? $unit->minus($nrv)->multipliedBy($row['qty'])->toScale(2, RoundingMode::HalfUp) : BigDecimal::zero();
                $required = $required->plus($writeDown);
                $nrvRows[] = ['item' => $item, 'qty' => $row['qty'], 'unit_cost' => $unit, 'nrv' => $nrv, 'write_down' => $writeDown];
            }
        }

        $wip = array_filter($this->wipAsOf($asOf, $warehouseId), fn (BigDecimal $value): bool => ! $value->isZero());
        $wipTotal = array_reduce($wip, fn (BigDecimal $sum, BigDecimal $value): BigDecimal => $sum->plus($value), BigDecimal::zero());

        if ($wip !== []) {
            $total = $total->plus($wipTotal);
            $groups['Work in process'] = ['label' => 'Work in process', 'costing' => 'Actual (production orders)', 'items' => count($wip), 'value' => $wipTotal];
        }

        usort($nrvRows, fn (array $a, array $b): int => $b['write_down']->compareTo($a['write_down']) ?: strcmp($a['item']->sku, $b['item']->sku));
        $allowance = $this->accountBalance([self::ALLOWANCE_ACCOUNT], $asOf)->negated();
        [$slowValue, $slowCount] = $this->slowMoving($stock, $asOf);
        $needed = $required->minus($allowance);

        return [
            'total' => $total,
            'item_count' => count($stock),
            'groups' => array_values($groups),
            'gl_balance' => $this->accountBalance($this->inventoryAccounts(), $asOf),
            'pending_entries' => InventoryJournalEntry::query()
                ->where('company_id', Company::current()->id)
                ->where('status', JournalStatus::Pending)
                ->whereDate('entry_date', '<=', $asOf)
                ->where(fn (Builder $query) => $query->whereIn('debit_account', $this->inventoryAccounts())->orWhereIn('credit_account', $this->inventoryAccounts()))
                ->count(),
            'allowance' => $allowance,
            'nrv_rows' => $nrvRows,
            'write_down_needed' => $needed->isNegative() ? BigDecimal::zero() : $needed,
            'slow_value' => $slowValue,
            'slow_count' => $slowCount,
            'wip' => $wipTotal,
            'wip_orders' => count($wip),
        ];
    }

    /**
     * WIP value per production order at the end of $asOf: debits minus credits of the WIP account(s) on the
     * order's journals (stock moves of its production documents, applied labour/overhead, scrap, variance).
     * With a warehouse, only orders whose source location is in it.
     *
     * @return array<int, BigDecimal> production order id => WIP value
     */
    public function wipAsOf(string $asOf, ?int $warehouseId = null): array
    {
        $accounts = $this->wipAccounts();
        $marks = implode(', ', array_fill(0, count($accounts), '?'));
        $rows = DB::table('inventory_journal_entries as j')
            ->leftJoin('stock_documents as d', 'd.id', '=', 'j.stock_document_id')
            ->where('j.company_id', Company::current()->id)
            ->whereDate('j.entry_date', '<=', $asOf)
            ->where(fn (QueryBuilder $query) => $query->whereIn('j.debit_account', $accounts)->orWhereIn('j.credit_account', $accounts))
            ->selectRaw('COALESCE(j.production_order_id, CASE WHEN d.source_type = ? THEN d.source_id END) as order_id', [(new ProductionOrder)->getMorphClass()])
            ->selectRaw("SUM(CASE WHEN j.debit_account IN ({$marks}) THEN j.amount ELSE 0 END) as debit", $accounts)
            ->selectRaw("SUM(CASE WHEN j.credit_account IN ({$marks}) THEN j.amount ELSE 0 END) as credit", $accounts)
            ->groupBy('order_id')
            ->get();
        $values = [];

        foreach ($rows as $row) {
            if ($row->order_id !== null) {
                $values[(int) $row->order_id] = BigDecimal::of((string) $row->debit)->minus(BigDecimal::of((string) $row->credit));
            }
        }

        if ($warehouseId !== null && $values !== []) {
            $inWarehouse = ProductionOrder::query()
                ->join('locations', 'locations.id', '=', 'production_orders.source_location_id')
                ->whereIn('production_orders.id', array_keys($values))
                ->where('locations.warehouse_id', $warehouseId)
                ->pluck('production_orders.id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $values = array_intersect_key($values, array_flip($inWarehouse));
        }

        return $values;
    }

    /**
     * Production orders in process at the end of $asOf (released on or before it, not closed or cancelled by then)
     * with their WIP value.
     *
     * @return list<array{order: ProductionOrder, value: BigDecimal}>
     */
    public function wipOrders(string $asOf, ?int $warehouseId = null): array
    {
        $values = $this->wipAsOf($asOf, $warehouseId);
        $end = CarbonImmutable::parse($asOf)->endOfDay();
        $orders = ProductionOrder::query()
            ->with(['item.baseUom', 'sourceLocation'])
            ->where('company_id', Company::current()->id)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $open) => $open
                    ->whereNotNull('released_at')
                    ->where('released_at', '<=', $end)
                    ->where('status', '!=', ProductionOrderStatus::Cancelled)
                    ->where(fn (Builder $closed) => $closed->whereNull('closed_at')->orWhere('closed_at', '>', $end)))
                ->orWhereIn('id', array_keys(array_filter($values, fn (BigDecimal $value): bool => ! $value->isZero()))))
            ->orderBy('number')
            ->get();
        $rows = [];

        foreach ($orders as $order) {
            if ($warehouseId !== null && $order->sourceLocation?->warehouse_id !== $warehouseId) {
                continue;
            }

            $rows[] = ['order' => $order, 'value' => $values[$order->id] ?? BigDecimal::zero()];
        }

        return $rows;
    }

    /**
     * Save NRV estimates and post the write-down still needed today: Dr write-down (5195) / Cr allowance (1149).
     *
     * @param  array<int, string|null>  $nrv  item id => NRV per base unit (null clears the estimate)
     */
    public function postWriteDown(User $user, array $nrv): InventoryJournalEntry
    {
        return DB::transaction(function () use ($user, $nrv): InventoryJournalEntry {
            $companyId = Company::current()->id;

            foreach ($nrv as $itemId => $value) {
                if ($value === null || trim($value) === '') {
                    ItemNrvEstimate::query()->where('item_id', $itemId)->delete();

                    continue;
                }

                ItemNrvEstimate::query()->updateOrCreate(['item_id' => $itemId], [
                    'company_id' => $companyId,
                    'nrv_per_unit' => (string) BigDecimal::of($value)->toScale(6, RoundingMode::HalfUp),
                    'updated_by' => $user->id,
                ]);
            }

            $today = CarbonImmutable::today()->toDateString();
            $needed = $this->valuation($today, null, 'category')['write_down_needed'];

            if (! $needed->isPositive()) {
                throw new StockRuleException('Nothing to write down: the allowance already covers cost above NRV.', 'nrv');
            }

            $entry = InventoryJournalEntry::query()->create([
                'company_id' => $companyId,
                'stock_document_id' => null,
                'stock_move_id' => null,
                'entry_date' => $today,
                'debit_account' => InventorySetting::current()->defaultAccounts()[AccountRole::WriteDown->value],
                'credit_account' => self::ALLOWANCE_ACCOUNT,
                'amount' => (string) $needed->toScale(4),
                'memo' => "NRV write-down as of {$today}",
                'status' => JournalStatus::Pending,
            ]);

            ActivityLogger::record('inventory.write_down_posted', $entry, 'Posted an NRV write-down of '.Format::money($needed).'.');

            return $entry;
        });
    }

    /**
     * BIR inventory list for a calendar year: one row per item with opening, in, out, closing, unit cost, total.
     *
     * The WIP tab lists production orders in process at year end: in = planned, out = produced so far,
     * closing = still in process, total = the order's WIP value (GL 1160).
     *
     * Stock we own at subcontractors is part of the closing quantity; the row's note says how much of it is there
     * ("incl. 5 at subcontractor"), shown after the description.
     *
     * @return array<string, list<array{item: Item, reference?: string, note?: string, opening: BigDecimal, in: BigDecimal, out: BigDecimal, closing: BigDecimal, unit_cost: BigDecimal, total: BigDecimal}>>
     */
    public function birList(int $year, ?int $warehouseId = null): array
    {
        $start = sprintf('%04d-01-01', $year);
        $end = sprintf('%04d-12-31', $year);
        $opening = $this->stockAsOf(sprintf('%04d-12-31', $year - 1), $warehouseId);
        $closing = $this->stockAsOf($end, $warehouseId);
        $atSubcontractors = $this->stockAsOf($end, $warehouseId, [LocationType::Subcontractor->value]);
        $inbound = $this->boundaryTotals($start, $end, $warehouseId, true);
        $outbound = $this->boundaryTotals($start, $end, $warehouseId, false);
        $ids = array_unique([...array_keys($opening), ...array_keys($closing), ...array_keys($inbound), ...array_keys($outbound)]);
        $items = Item::query()->with('baseUom')->whereIn('id', $ids)->orderBy('sku')->get();
        $tabs = ['rm' => [], 'wip' => [], 'fg' => [], 'supplies' => []];

        foreach ($items as $item) {
            $open = $opening[$item->id]['qty'] ?? BigDecimal::zero();
            $in = $inbound[$item->id] ?? BigDecimal::zero();
            $out = $outbound[$item->id] ?? BigDecimal::zero();
            $close = $closing[$item->id]['qty'] ?? BigDecimal::zero();
            $value = $closing[$item->id]['value'] ?? BigDecimal::zero();

            if ($open->isZero() && $in->isZero() && $out->isZero() && $close->isZero()) {
                continue;
            }

            $unit = $close->isPositive() ? $value->dividedBy($close, 4, RoundingMode::HalfUp) : BigDecimal::of($item->average_cost)->toScale(4, RoundingMode::HalfUp);
            $atSubcontractor = $atSubcontractors[$item->id]['qty'] ?? BigDecimal::zero();
            $tabs[self::birClass($item->item_class)][] = [
                'item' => $item,
                ...($atSubcontractor->isZero() ? [] : ['note' => 'incl. '.Format::qty($atSubcontractor, $item->baseUom->rounding_precision ?? 4).' at subcontractor']),
                'opening' => $open,
                'in' => $in,
                'out' => $out,
                'closing' => $close,
                'unit_cost' => $unit,
                'total' => $value->toScale(2, RoundingMode::HalfUp),
            ];
        }

        foreach ($this->wipOrders($end, $warehouseId) as ['order' => $order, 'value' => $value]) {
            if ($order->item === null) {
                continue;
            }

            $planned = BigDecimal::of($order->planned_qty);
            $produced = BigDecimal::of($order->produced_qty);
            $remaining = $planned->minus($produced);
            $remaining = $remaining->isNegative() ? BigDecimal::zero() : $remaining;
            $tabs['wip'][] = [
                'item' => $order->item,
                'reference' => $order->number,
                'opening' => BigDecimal::zero(),
                'in' => $planned,
                'out' => $produced,
                'closing' => $remaining,
                'unit_cost' => $remaining->isPositive() ? $value->dividedBy($remaining, 4, RoundingMode::HalfUp) : BigDecimal::zero(),
                'total' => $value->toScale(2, RoundingMode::HalfUp),
            ];
        }

        return $tabs;
    }

    /**
     * BIR class of an item class. WIP holds open production orders (see birList), not items;
     * semi-finished stock goes to FG until the accountant confirms otherwise.
     */
    public static function birClass(ItemClass $class): string
    {
        return match ($class) {
            ItemClass::RawMaterial => 'rm',
            ItemClass::FinishedGood, ItemClass::SemiFinished, ItemClass::ByProduct, ItemClass::Merchandise => 'fg',
            ItemClass::Packaging, ItemClass::SparePart => 'supplies',
        };
    }

    /**
     * Posted moves that cross the company boundary (in or out of stock) in a period: the inventory book.
     *
     * @return Builder<StockMove>
     */
    public function bookQuery(string $from, string $to, ?int $itemId, ?int $warehouseId): Builder
    {
        return StockMove::query()
            ->with(['item.baseUom', 'lot:id,lot_no', 'fromLocation', 'toLocation', 'document.reversalOf:id,number'])
            ->select('stock_moves.*')
            ->join('locations as fl', 'fl.id', '=', 'stock_moves.from_location_id')
            ->join('locations as tl', 'tl.id', '=', 'stock_moves.to_location_id')
            ->where('stock_moves.company_id', Company::current()->id)
            ->whereDate('stock_moves.posted_at', '>=', $from)
            ->whereDate('stock_moves.posted_at', '<=', $to)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $out) => $out->where($this->inScope('fl', $warehouseId))->where($this->outOfScope('tl', $warehouseId)))
                ->orWhere(fn (Builder $in) => $in->where($this->outOfScope('fl', $warehouseId))->where($this->inScope('tl', $warehouseId))))
            ->when($itemId !== null, fn (Builder $query) => $query->where('stock_moves.item_id', $itemId))
            ->orderBy('stock_moves.posted_at')
            ->orderBy('stock_moves.id');
    }

    /**
     * One inventory book line.
     *
     * @return array{date: string, reference: string, item_code: string, item_name: string, description: string, unit: string, qty_in: string|null, qty_out: string|null, unit_price: string, amount: string, is_reversal: bool}
     */
    public function bookLine(StockMove $move): array
    {
        $inbound = $move->toLocation?->holdsStock() === true;
        $precision = $move->item->baseUom->rounding_precision ?? 4;
        $document = $move->document;
        $qty = Format::qty($move->qty_base, $precision);
        $atSubcontractor = $move->fromLocation?->isSubcontractor() === true || $move->toLocation?->isSubcontractor() === true;
        $description = $document === null ? '' : ($document->reversalOf !== null
            ? "Reversal of {$document->reversalOf->number}"
            : $document->doc_type->label()
                .($document->partner_name !== null ? " · {$document->partner_name}" : '')
                .($move->lot !== null ? " · lot {$move->lot->lot_no}" : ''));
        $description .= $atSubcontractor ? ' · at subcontractor' : '';

        return [
            'date' => $move->posted_at->toDateString(),
            'reference' => $document->number ?? '',
            'item_code' => $move->item->sku ?? '',
            'item_name' => $move->item->name ?? '',
            'description' => $description,
            'unit' => $move->item->baseUom->symbol ?? '',
            'qty_in' => $inbound ? $qty : null,
            'qty_out' => $inbound ? null : $qty,
            'unit_price' => Format::cost($move->unit_cost),
            'amount' => Format::money($move->total_cost),
            'is_reversal' => $move->reversal_of_id !== null,
        ];
    }

    /** @return array{taxpayer: string, tin: string, branch: string, address: string, software: string, printed_by: string, printed_at: string} */
    public function taxpayerHeader(?User $user): array
    {
        $company = Company::current();
        $name = config('app.name');
        $version = config('app.version', '0.1.0');

        return [
            'taxpayer' => $company->name,
            'tin' => $company->tin ?? '—',
            'branch' => $company->branch_code ?? 'Head office',
            'address' => $company->address ?? '—',
            'software' => (is_string($name) ? $name : 'ERP').' v'.(is_string($version) ? $version : '0.1.0'),
            'printed_by' => $user->name ?? '—',
            'printed_at' => now()->format('d M Y H:i'),
        ];
    }

    /** @return list<string> */
    private function inventoryAccounts(): array
    {
        $defaults = InventorySetting::current()->defaultAccounts();

        return array_values(array_unique([...self::INVENTORY_ACCOUNTS, $defaults[AccountRole::Inventory->value], $defaults[AccountRole::Wip->value]]));
    }

    /** @return list<string> */
    private function wipAccounts(): array
    {
        $categoryAccounts = DB::table('item_categories')
            ->where('company_id', Company::current()->id)
            ->whereNotNull('wip_account')
            ->distinct()
            ->pluck('wip_account')
            ->map(fn ($account): string => (string) $account)
            ->all();

        return array_values(array_unique(['1160', InventorySetting::current()->defaultAccounts()[AccountRole::Wip->value], ...$categoryAccounts]));
    }

    /**
     * Debit minus credit of the accounts up to a date.
     *
     * @param  list<string>  $accounts
     */
    private function accountBalance(array $accounts, string $asOf): BigDecimal
    {
        $base = fn (string $side) => (string) InventoryJournalEntry::query()
            ->where('company_id', Company::current()->id)
            ->whereDate('entry_date', '<=', $asOf)
            ->whereIn($side, $accounts)
            ->sum('amount');

        return BigDecimal::of($base('debit_account'))->minus(BigDecimal::of($base('credit_account')));
    }

    /**
     * Items with stock and no move in the 180 days up to the date.
     *
     * @param  array<int, array{qty: BigDecimal, value: BigDecimal}>  $stock
     * @return array{0: BigDecimal, 1: int}
     */
    private function slowMoving(array $stock, string $asOf): array
    {
        $cutoff = CarbonImmutable::parse($asOf)->subDays(180)->toDateString();
        $recent = StockMove::query()
            ->whereIn('item_id', array_keys($stock))
            ->whereDate('posted_at', '>', $cutoff)
            ->whereDate('posted_at', '<=', $asOf)
            ->distinct()
            ->pluck('item_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $value = BigDecimal::zero();
        $count = 0;

        foreach ($stock as $itemId => $row) {
            if ($row['qty']->isPositive() && ! in_array($itemId, $recent, true)) {
                $value = $value->plus($row['value']);
                $count++;
            }
        }

        return [$value, $count];
    }

    /** @return array<int, BigDecimal> item id => qty that entered (or left) stock in the period */
    private function boundaryTotals(string $from, string $to, ?int $warehouseId, bool $inbound): array
    {
        $rows = DB::table('stock_moves')
            ->join('locations as fl', 'fl.id', '=', 'stock_moves.from_location_id')
            ->join('locations as tl', 'tl.id', '=', 'stock_moves.to_location_id')
            ->where('stock_moves.company_id', Company::current()->id)
            ->whereDate('stock_moves.posted_at', '>=', $from)
            ->whereDate('stock_moves.posted_at', '<=', $to)
            ->where(fn (QueryBuilder $query) => $inbound
                ? $query->where($this->outOfScope('fl', $warehouseId))->where($this->inScope('tl', $warehouseId))
                : $query->where($this->inScope('fl', $warehouseId))->where($this->outOfScope('tl', $warehouseId)))
            ->groupBy('stock_moves.item_id')
            ->selectRaw('stock_moves.item_id, SUM(stock_moves.qty_base) as qty')
            ->get();
        $totals = [];

        foreach ($rows as $row) {
            $totals[(int) $row->item_id] = BigDecimal::of((string) $row->qty);
        }

        return $totals;
    }

    /**
     * The location (alias) holds owned stock inside the reported scope: an internal/transit location, and with a
     * warehouse filter only that warehouse's locations. A move crosses the scope boundary when exactly one end is in.
     */
    private function inScope(string $alias, ?int $warehouseId): Closure
    {
        return function ($query) use ($alias, $warehouseId): void {
            $query->whereIn("{$alias}.type", self::HOLDING)
                ->when($warehouseId !== null, fn ($inside) => $inside->where("{$alias}.warehouse_id", $warehouseId));
        };
    }

    private function outOfScope(string $alias, ?int $warehouseId): Closure
    {
        return function ($query) use ($alias, $warehouseId): void {
            $query->where(fn ($outside) => $outside->whereNotIn("{$alias}.type", self::HOLDING)
                ->when($warehouseId !== null, fn ($other) => $other->orWhereNull("{$alias}.warehouse_id")->orWhere("{$alias}.warehouse_id", '!=', $warehouseId)));
        };
    }
}
