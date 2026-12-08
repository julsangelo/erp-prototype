<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LocationType;
use App\Inventory\Format;
use App\Inventory\StockFigures;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\ItemValuation;
use App\Models\Lot;
use App\Models\ReorderRule;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class OverviewController extends Controller
{
    use InventoryPages;

    private const int DEFAULT_EXPIRY_ALERT_DAYS = 30;

    public function __construct(private readonly StockFigures $figures) {}

    public function __invoke(): Response
    {
        Gate::authorize('inventory.items.view');

        $companyId = Company::current()->id;
        $settings = InventorySetting::current();
        $costs = $this->canSeeCosts();
        $belowReorder = $this->belowReorder($companyId);
        $expiring = $settings->enabled(Feature::Lots) && $settings->enabled(Feature::Expiry) ? $this->expiring($companyId) : [];
        $expiringValue = BigDecimal::zero();

        foreach ($expiring as $row) {
            $expiringValue = $expiringValue->plus($row['value']);
        }

        return Inertia::render('inventory/overview', [
            'kpis' => [
                'inventory_value' => $costs ? Format::money($this->inventoryValue($companyId)) : null,
                'value_by_class' => $costs ? $this->valueByClass($companyId) : null,
                'below_reorder_count' => count($belowReorder),
                'expiring_lots_count' => count($expiring),
                'expiring_value' => $costs ? Format::money($expiringValue) : null,
                'awaiting_approval_count' => StockDocument::query()->where('company_id', $companyId)->where('status', DocumentStatus::ForApproval)->count(),
            ],
            'belowReorder' => $belowReorder,
            'expiring' => array_map(fn (array $row): array => array_diff_key($row, ['value' => true]), $expiring),
            'recentMoves' => $this->recentMoves($companyId),
        ]);
    }

    private function inventoryValue(int $companyId): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach (ItemValuation::query()->where('company_id', $companyId)->pluck('total_value') as $value) {
            $total = $total->plus((string) $value);
        }

        return $total;
    }

    /** @return list<array{label: string, value: string}> */
    private function valueByClass(int $companyId): array
    {
        $totals = [];

        foreach (ItemValuation::query()->with('item:id,item_class')->where('company_id', $companyId)->get() as $valuation) {
            $class = $valuation->item?->item_class;

            if ($class !== null) {
                $totals[$class->value] = ($totals[$class->value] ?? BigDecimal::zero())->plus($valuation->total_value);
            }
        }

        $rows = [];

        foreach (ItemClass::cases() as $class) {
            if (isset($totals[$class->value]) && ! $totals[$class->value]->isZero()) {
                $rows[] = ['label' => $class->label(), 'value' => Format::money($totals[$class->value])];
            }
        }

        return $rows;
    }

    /**
     * Items whose on-hand stock in a warehouse is below the reorder rule's minimum.
     *
     * @return list<array{id: int, sku: string, name: string, on_hand: string, min_qty: string, suggested: string, uom: string}>
     */
    private function belowReorder(int $companyId): array
    {
        $rows = [];
        $rules = ReorderRule::query()->with('item.baseUom')->where('company_id', $companyId)->get();

        foreach ($rules as $rule) {
            $item = $rule->item;

            if ($item === null) {
                continue;
            }

            $onHand = $this->figures->sum(
                $this->figures->balances()->with(['location', 'lot'])
                    ->where('item_id', $item->id)
                    // Components at a subcontractor are not on hand for reordering (same rule as replenishment).
                    ->whereHas('location', fn (Builder $query) => $query->where('warehouse_id', $rule->warehouse_id)->where('type', '!=', LocationType::Subcontractor))
                    ->get(),
            )['on_hand'];

            if (! $onHand->isLessThan($rule->min_qty)) {
                continue;
            }

            $suggested = BigDecimal::of($rule->max_qty)->minus($onHand);
            $multiple = BigDecimal::of($rule->multiple);

            if ($multiple->isPositive()) {
                $suggested = $suggested->dividedBy($multiple, 0, RoundingMode::Up)->multipliedBy($multiple);
            }

            $precision = $item->baseUom->rounding_precision ?? 4;
            $rows[] = [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'on_hand' => Format::qty($onHand, $precision),
                'min_qty' => Format::qty($rule->min_qty, $precision),
                'suggested' => Format::qty($suggested->isNegative() ? BigDecimal::zero() : $suggested, $precision),
                'uom' => $item->baseUom->symbol ?? '',
            ];
        }

        return $rows;
    }

    /**
     * Lots with stock that expire within the item's alert window (30 days by default).
     *
     * @return list<array{lot_no: string, item: string, expiry_date: string, days_left: int, qty: string, uom: string, value: BigDecimal}>
     */
    private function expiring(int $companyId): array
    {
        $today = CarbonImmutable::today();
        $rows = [];
        $lots = Lot::query()
            ->with('item.baseUom', 'item.valuation')
            ->where('company_id', $companyId)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $today->addDays(366)->toDateString())
            ->whereIn('id', StockBalance::query()->where('qty_on_hand', '>', 0)->whereNotNull('lot_id')->select('lot_id'))
            ->orderBy('expiry_date')
            ->get();

        foreach ($lots as $lot) {
            $item = $lot->item;
            $expiry = $lot->expiry_date;

            if ($item === null || $expiry === null) {
                continue;
            }

            $daysLeft = (int) $today->diffInDays($expiry, false);

            if ($daysLeft > ($item->expiry_alert_days ?? self::DEFAULT_EXPIRY_ALERT_DAYS)) {
                continue;
            }

            $qty = $this->figures->sum($this->figures->balances()->with(['location', 'lot'])->where('lot_id', $lot->id)->get())['on_hand'];
            $rows[] = [
                'lot_no' => $lot->lot_no,
                'item' => $item->name,
                'expiry_date' => $expiry->toDateString(),
                'days_left' => $daysLeft,
                'qty' => Format::qty($qty, $item->baseUom->rounding_precision ?? 4),
                'uom' => $item->baseUom->symbol ?? '',
                'value' => $qty->multipliedBy($item->valuation->average_cost ?? '0'),
            ];
        }

        return $rows;
    }

    /** @return array<int, array<string, int|string|null>> */
    private function recentMoves(int $companyId): array
    {
        return StockMove::query()
            ->with(['item.baseUom', 'fromLocation', 'toLocation', 'document:id,number,doc_type', 'creator:id,name'])
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(function (StockMove $move): array {
                $from = $move->fromLocation;
                $to = $move->toLocation;
                $precision = $move->item->baseUom->rounding_precision ?? 4;
                $qty = Format::qty($move->qty_base, $precision).' '.($move->item->baseUom->symbol ?? '');
                $sign = match (true) {
                    ($to?->holdsStock() ?? false) && ! ($from?->holdsStock() ?? false) => '+',
                    ($from?->holdsStock() ?? false) && ! ($to?->holdsStock() ?? false) => '−',
                    default => '',
                };

                return [
                    'posted_at' => $move->posted_at->toDateString(),
                    'document_number' => $move->document->number ?? '',
                    'document_id' => $move->document_id,
                    'type_label' => $move->document?->doc_type->label() ?? '',
                    'item' => $move->item->name ?? '',
                    'route' => $this->locationLabel($from).' → '.$this->locationLabel($to),
                    'qty' => $sign.$qty,
                    'by' => $this->userName($move->creator),
                ];
            })
            ->values()
            ->all();
    }
}
