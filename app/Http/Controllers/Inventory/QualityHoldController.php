<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Inventory\QualityHoldService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\StockMove;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class QualityHoldController extends Controller
{
    use InventoryPages;

    public function __construct(private readonly QualityHoldService $holds) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.items.view');
        $this->ensureFeature();

        $lots = $this->holds->heldLots()->with('item.baseUom')->orderBy('created_at')->get();
        $selectedId = $this->queryInt($request, 'lot');
        $selected = $lots->firstWhere('id', $selectedId) ?? $lots->first();

        return Inertia::render('inventory/quality-hold/index', [
            'lots' => $lots->map(fn (Lot $lot): array => [
                'id' => $lot->id,
                'lot_no' => $lot->lot_no,
                'item' => $lot->item->name ?? '',
                'sku' => $lot->item->sku ?? '',
                'qty' => $this->qty($lot, $this->heldQty($lot)),
                'source' => $this->source($lot),
                'waiting' => $this->waiting($lot),
            ])->values()->all(),
            'selected' => $selected === null ? null : [
                'id' => $selected->id,
                'lot_no' => $selected->lot_no,
                'item' => $selected->item->name ?? '',
                'qty' => $this->qty($selected, $this->heldQty($selected)),
                'qty_raw' => Format::raw($this->heldQty($selected)),
                'locations' => StockBalance::query()->with('location')->where('lot_id', $selected->id)->where('qty_on_hand', '>', 0)->get()
                    ->map(fn (StockBalance $balance): string => ($balance->location->code ?? '').' · '.$this->qty($selected, BigDecimal::of($balance->qty_on_hand)))->values()->all(),
                'source' => $this->source($selected),
                'mfg_date' => $selected->mfg_date?->toDateString(),
                'qc_status' => $selected->qc_status->value,
                'tests' => $selected->qc_tests ?? [],
                'has_pending' => $selected->hasPendingTests(),
            ],
            'locations' => Location::query()
                ->where('company_id', Company::current()->id)
                ->where('type', LocationType::Internal)
                ->where('is_quarantine', false)
                ->where('status', RecordStatus::Active)
                ->orderBy('code')
                ->get(['id', 'code'])
                ->map(fn (Location $location): array => ['value' => (string) $location->id, 'label' => $location->code])
                ->values()
                ->all(),
            'canRelease' => Gate::allows('inventory.qc.release'),
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function tests(Request $request, Lot $lot): RedirectResponse
    {
        Gate::authorize('inventory.qc.release');
        $this->ensureFeature($lot);

        $data = $request->validate([
            'tests' => ['present', 'array', 'max:50'],
            'tests.*.test' => ['required', 'string', 'max:120'],
            'tests.*.spec' => ['nullable', 'string', 'max:120'],
            'tests.*.result' => ['nullable', 'string', 'max:120'],
            'tests.*.status' => ['required', Rule::in(['pass', 'fail', 'pending'])],
        ]);

        /** @var list<array{test: string, spec?: string|null, result?: string|null, status: string}> $tests */
        $tests = array_values($data['tests']);
        $this->holds->saveTests($lot, $tests);
        Inertia::flash('message', "QC results of {$lot->lot_no} saved.");

        return to_route('inventory.qc.index', ['lot' => $lot->id]);
    }

    public function release(Request $request, Lot $lot): RedirectResponse
    {
        Gate::authorize('inventory.qc.release');
        $this->ensureFeature($lot);

        $data = $request->validate([
            'decision' => ['required', Rule::in(QualityHoldService::DECISIONS)],
            'qty' => ['nullable', 'numeric', 'gt:0', 'required_if:decision,partial'],
            'to_location_id' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $document = $this->holds->decide(
            $lot,
            $user,
            $data['decision'],
            isset($data['qty']) ? (string) $data['qty'] : null,
            isset($data['to_location_id']) ? (int) $data['to_location_id'] : null,
            (string) $request->input('idempotency_key', Str::uuid()),
        );

        Inertia::flash('message', $data['decision'] === 'reject'
            ? "Lot {$lot->lot_no} rejected".($document !== null ? "; scrap {$document->number} created." : '.')
            : "Lot {$lot->lot_no} released".($document !== null ? " with {$document->number}." : '.'));

        return to_route('inventory.qc.index');
    }

    private function heldQty(Lot $lot): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach (StockBalance::query()->with('location')->where('lot_id', $lot->id)->where('qty_on_hand', '>', 0)->get() as $balance) {
            if ($balance->location?->holdsStock() === true) {
                $total = $total->plus($balance->qty_on_hand);
            }
        }

        return $total;
    }

    private function qty(Lot $lot, BigDecimal $qty): string
    {
        return Format::qty($qty, $lot->item->baseUom->rounding_precision ?? 4).' '.($lot->item->baseUom->symbol ?? '');
    }

    private function source(Lot $lot): ?string
    {
        $move = StockMove::query()->with('document:id,number')->where('lot_id', $lot->id)->orderBy('id')->first();

        return $move?->document?->number;
    }

    private function waiting(Lot $lot): string
    {
        $days = (int) ($lot->created_at?->diffInDays(now()) ?? 0);

        return $days < 1 ? 'today' : $days.' '.Str::plural('day', $days);
    }

    private function ensureFeature(?Lot $lot = null): void
    {
        abort_unless(InventorySetting::current()->enabled(Feature::QualityHold), 404);
        abort_unless($lot === null || $lot->company_id === Company::current()->id, 404);
    }
}
