<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\Format;
use App\Inventory\LotTraceService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Lot;
use App\Models\Serial;
use App\Models\User;
use App\Support\CsvCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Lots and serials with trace (backward to suppliers, forward to customers) and recall.
 */
class LotController extends Controller
{
    use InventoryPages;

    public function __construct(private readonly LotTraceService $trace) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.items.view');
        $settings = InventorySetting::current();
        abort_unless($settings->enabled(Feature::Lots) || $settings->enabled(Feature::Serials), 404);

        $page = $this->pageFilters($request);
        $lotsOn = $settings->enabled(Feature::Lots);
        $tab = $request->query('tab') === 'serials' || ! $lotsOn ? 'serials' : 'lots';
        $pattern = '%'.$page['search'].'%';
        $companyId = Company::current()->id;
        $onHand = DB::table('stock_balances')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->whereIn('locations.type', [LocationType::Internal->value, LocationType::Transit->value])
            ->groupBy('stock_balances.lot_id')
            ->selectRaw('stock_balances.lot_id, SUM(stock_balances.qty_on_hand) as qty');

        $lots = Lot::query()
            ->with('item.baseUom')
            ->leftJoinSub($onHand, 'on_hand', 'on_hand.lot_id', '=', 'lots.id')
            ->select(['lots.*', 'on_hand.qty as on_hand_qty'])
            ->where('lots.company_id', $companyId)
            ->when($page['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('lots.lot_no', $pattern)
                ->orWhereLike('lots.supplier_lot_no', $pattern)
                ->orWhereHas('item', fn (Builder $item) => $item->whereLike('sku', $pattern)->orWhereLike('name', $pattern))))
            ->orderByDesc('lots.id')
            ->paginate($page['per_page'], ['*'], 'page', $page['page']);

        $serials = $tab !== 'serials' ? null : Serial::query()
            ->with(['item:id,sku,name', 'lot:id,lot_no'])
            ->where('company_id', $companyId)
            ->when($page['search'] !== '', fn (Builder $query) => $query->whereLike('serial_no', $pattern))
            ->orderByDesc('id')
            ->paginate($page['per_page'], ['*'], 'page', $page['page']);

        $selectedId = $this->queryInt($request, 'lot');
        $selected = $selectedId === null ? null : Lot::query()->with('item.baseUom')->where('company_id', $companyId)->find($selectedId);
        $selected ??= $lotsOn && $tab === 'lots' ? $lots->getCollection()->first() : null;

        return Inertia::render('inventory/lots/index', [
            'tab' => $tab,
            'filters' => $page,
            'tabCounts' => [
                'lots' => Lot::query()->where('company_id', $companyId)->count(),
                'serials' => Serial::query()->where('company_id', $companyId)->count(),
            ],
            'lots' => $lots->through(fn (Lot $lot): array => [
                'id' => $lot->id,
                'lot_no' => $lot->lot_no,
                'item' => $lot->item->name ?? '',
                'sku' => $lot->item->sku ?? '',
                'mfg_date' => $lot->mfg_date?->toDateString(),
                'expiry_date' => $lot->expiry_date?->toDateString(),
                'on_hand' => Format::qty((string) ($lot->getAttribute('on_hand_qty') ?? '0'), $lot->item->baseUom->rounding_precision ?? 4).' '.($lot->item->baseUom->symbol ?? ''),
                'qc_status' => $lot->qc_status->value,
            ]),
            'serials' => $serials?->through(fn (Serial $serial): array => [
                'id' => $serial->id,
                'serial_no' => $serial->serial_no,
                'item' => $serial->item->name ?? '',
                'sku' => $serial->item->sku ?? '',
                'lot' => $serial->lot?->lot_no,
                'status' => $serial->status,
            ]),
            'selected' => $selected === null ? null : [
                'id' => $selected->id,
                'lot_no' => $selected->lot_no,
                'item' => $selected->item->name ?? '',
                'mfg_date' => $selected->mfg_date?->toDateString(),
                'expiry_date' => $selected->expiry_date?->toDateString(),
                'qc_status' => $selected->qc_status->value,
                'trace' => $this->trace->trace($selected),
            ],
            'canRecall' => Gate::allows('inventory.qc.release'),
            'lotsEnabled' => $lotsOn,
            'pageSizes' => $this->pageSizes,
        ]);
    }

    public function trace(Lot $lot): StreamedResponse
    {
        Gate::authorize('inventory.items.view');
        $this->ensureLots($lot);
        $rows = $this->trace->csvRows($lot);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            foreach ($rows as $row) {
                fputcsv($out, array_map(CsvCell::safe(...), $row), escape: '');
            }

            fclose($out);
        }, "trace-{$lot->lot_no}.csv", ['Content-Type' => 'text/csv']);
    }

    public function recall(Request $request, Lot $lot): RedirectResponse
    {
        Gate::authorize('inventory.qc.release');
        $this->ensureLots($lot);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $result = $this->trace->recall($lot, $user);
        $customers = $result['customers'] === [] ? 'No customers received it.' : 'Contact: '.implode(', ', $result['customers']).'.';
        Inertia::flash('message', 'Recall started. On hold: '.implode(', ', $result['lots']).'. '.$customers);

        return to_route('inventory.lots.index', ['lot' => $lot->id]);
    }

    private function ensureLots(Lot $lot): void
    {
        abort_unless(InventorySetting::current()->enabled(Feature::Lots), 404);
        abort_unless($lot->company_id === Company::current()->id, 404);
    }
}
