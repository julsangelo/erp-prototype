<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\CountStatus;
use App\Inventory\Enums\CountType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Inventory\StockCountService;
use App\Models\Company;
use App\Models\Location;
use App\Models\ReasonCode;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\User;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class StockCountController extends Controller
{
    use InventoryPages;

    public function __construct(private readonly StockCountService $counts) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.items.view');

        $page = $this->pageFilters($request);
        $status = CountStatus::tryFrom($this->queryString($request, 'status'))->value ?? '';
        $pattern = '%'.$page['search'].'%';
        $counts = StockCount::query()
            ->with(['warehouse', 'location', 'creator:id,name'])
            ->withCount(['lines', 'lines as counted_count' => fn (Builder $query) => $query->whereNotNull('counted_qty')])
            ->where('company_id', Company::current()->id)
            ->when($status !== '', fn (Builder $query) => $query->where('status', $status))
            ->when($page['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query->whereLike('number', $pattern)->orWhereLike('name', $pattern)))
            ->orderByDesc('id')
            ->paginate($page['per_page'], ['*'], 'page', $page['page']);

        return Inertia::render('inventory/counts/index', [
            'filters' => [...$page, 'status' => $status],
            'statuses' => array_map(fn (CountStatus $case): array => ['value' => $case->value, 'label' => $case->label()], CountStatus::cases()),
            'counts' => $counts->through(fn (StockCount $count): array => [
                'id' => $count->id,
                'number' => $count->number,
                'name' => $count->name,
                'type_label' => $count->count_type->label(),
                'scope' => $this->scope($count),
                'status' => $count->status->value,
                'lines_total' => (int) $count->getAttribute('lines_count'),
                'lines_counted' => (int) $count->getAttribute('counted_count'),
                'snapshot_at' => $count->snapshot_at?->format('d M Y H:i'),
                'created_by' => $this->userName($count->creator),
            ]),
            'pageSizes' => $this->pageSizes,
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('inventory.documents.create');

        $companyId = Company::current()->id;

        return Inertia::render('inventory/counts/create', [
            'warehouses' => Warehouse::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('code')->get(['id', 'code', 'name']),
            'locations' => Location::query()->where('company_id', $companyId)->whereIn('type', [LocationType::Internal, LocationType::Subcontractor])->where('status', RecordStatus::Active)->orderBy('code')->get(['id', 'warehouse_id', 'code', 'type'])
                ->map(fn (Location $location): array => ['id' => $location->id, 'warehouse_id' => $location->warehouse_id, 'code' => $location->isSubcontractor() ? "{$location->code} (at subcontractor)" : $location->code])->values()->all(),
            'countTypes' => array_map(fn (CountType $case): array => ['value' => $case->value, 'label' => $case->label()], CountType::cases()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'count_type' => ['required', Rule::enum(CountType::class)],
            'warehouse_id' => ['required', 'integer'],
            'location_id' => ['nullable', 'integer'],
            'counters' => ['nullable', 'string', 'max:255'],
        ]);

        $count = $this->counts->create($this->actor($request), $data);
        Inertia::flash('message', "Created {$count->number}. Start the count to take the snapshot.");

        return to_route('inventory.counts.show', $count);
    }

    public function show(Request $request, StockCount $count): Response
    {
        Gate::authorize('inventory.items.view');
        $this->ensureCompany($count);

        $user = $this->actor($request);
        $costs = $this->canSeeCosts();
        $count->load(['warehouse', 'location', 'creator:id,name', 'adjustmentDocument:id,number']);
        $lines = $count->lines()->with(['item.baseUom', 'location', 'lot'])->get();
        $since = $this->counts->movesSinceSnapshot($count);
        $netValue = BigDecimal::zero();
        $withVariance = 0;
        $counted = 0;

        $rows = $lines->map(function (StockCountLine $line) use ($costs, $since, &$netValue, &$withVariance, &$counted): array {
            $precision = $line->item->baseUom->rounding_precision ?? 4;
            $variance = $line->variance_qty === null ? null : BigDecimal::of($line->variance_qty);
            $value = $variance?->multipliedBy($line->unit_cost_snapshot);
            $moves = $since[$line->id] ?? BigDecimal::zero();

            if ($line->counted_qty !== null) {
                $counted++;
            }

            if ($variance !== null && ! $variance->isZero()) {
                $withVariance++;
                $netValue = $netValue->plus($value);
            }

            return [
                'id' => $line->id,
                'item' => $line->item->name ?? '',
                'sku' => $line->item->sku ?? '',
                'location' => $line->location->code ?? '',
                'lot' => $line->lot?->lot_no,
                'uom' => $line->item->baseUom->symbol ?? '',
                'expected' => Format::qty($line->expected_qty, $precision),
                'counted_qty' => Format::raw($line->counted_qty),
                'variance' => $variance === null ? null : ($variance->isPositive() ? '+' : '').Format::qty($variance, $precision),
                'has_variance' => $variance !== null && ! $variance->isZero(),
                'value' => $costs && $value !== null ? Format::money($value) : null,
                'reason_code_id' => $line->reason_code_id,
                'moves_since' => $moves->isZero() ? null : ($moves->isPositive() ? '+' : '').Format::qty($moves, $precision),
            ];
        })->values()->all();

        $canApprove = $this->counts->approvalBlock($count, $user) === null;
        $canWork = $user->hasPermission('inventory.documents.create');

        return Inertia::render('inventory/counts/show', [
            'count' => [
                'id' => $count->id,
                'number' => $count->number,
                'name' => $count->name,
                'type_label' => $count->count_type->label(),
                'status' => $count->status->value,
                'scope' => $this->scope($count),
                'snapshot_at' => $count->snapshot_at?->format('d M Y H:i'),
                'counters' => $count->counters,
                'created_by' => $this->userName($count->creator),
                'adjustment_document' => $count->adjustmentDocument === null ? null : ['id' => $count->adjustmentDocument->id, 'number' => $count->adjustmentDocument->number],
            ],
            'stats' => [
                'lines_total' => count($rows),
                'lines_counted' => $counted,
                'lines_with_variance' => $withVariance,
                'net_variance_value' => $costs ? Format::money($netValue) : null,
            ],
            'lines' => $rows,
            'reasonCodes' => ReasonCode::query()->where('company_id', $count->company_id)->where('status', RecordStatus::Active)->orderBy('code')->get(['id', 'code', 'name']),
            'can' => [
                'start' => $canWork && $count->status === CountStatus::Draft,
                'save' => $canWork && $count->status === CountStatus::Counting,
                'submit' => $canWork && $count->status === CountStatus::Counting,
                'approve' => $canApprove && $count->status === CountStatus::ForApproval,
                'reject' => $canApprove && $count->status === CountStatus::ForApproval,
                'cancel' => $canWork && in_array($count->status, [CountStatus::Draft, CountStatus::Counting, CountStatus::ForApproval], true),
            ],
            'sodNotice' => $count->status === CountStatus::ForApproval && $user->hasPermission('inventory.counts.approve') && ! $canApprove
                ? 'You created, counted or submitted this count, so another approver must approve it.'
                : null,
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function start(Request $request, StockCount $count): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($count);
        $this->counts->start($count, $this->actor($request));
        Inertia::flash('message', 'Snapshot taken. Expected quantities are now frozen.');

        return to_route('inventory.counts.show', $count);
    }

    public function save(Request $request, StockCount $count): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($count);
        $this->counts->save($count, $this->actor($request), $this->lineInput($request));
        Inertia::flash('message', 'Counts saved.');

        return to_route('inventory.counts.show', $count);
    }

    public function submit(Request $request, StockCount $count): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($count);
        $user = $this->actor($request);

        if ($request->has('lines')) {
            $this->counts->save($count, $user, $this->lineInput($request));
        }

        $this->counts->submit($count, $user, $request->boolean('uncounted_as_zero'));
        Inertia::flash('message', 'Variances submitted for approval.');

        return to_route('inventory.counts.show', $count);
    }

    public function approve(Request $request, StockCount $count): RedirectResponse
    {
        Gate::authorize('inventory.counts.approve');
        $this->ensureCompany($count);
        $count = $this->counts->approve($count, $this->actor($request), (string) $request->input('idempotency_key', ''));
        Inertia::flash('message', "Approved {$count->number}.");

        return to_route('inventory.counts.show', $count);
    }

    public function reject(Request $request, StockCount $count): RedirectResponse
    {
        Gate::authorize('inventory.counts.approve');
        $this->ensureCompany($count);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:1000']]);
        $this->counts->reject($count, $this->actor($request), $data['comment'] ?? null);
        Inertia::flash('message', 'Count sent back to counting.');

        return to_route('inventory.counts.show', $count);
    }

    public function cancel(Request $request, StockCount $count): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($count);
        $this->counts->cancel($count, $this->actor($request));
        Inertia::flash('message', 'Count cancelled.');

        return to_route('inventory.counts.show', $count);
    }

    /** @return list<array{id: int, counted_qty?: string|null, reason_code_id?: int|null}> */
    private function lineInput(Request $request): array
    {
        $data = $request->validate([
            'lines' => ['present', 'array'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.counted_qty' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'lines.*.reason_code_id' => ['nullable', 'integer'],
        ]);
        $lines = [];

        foreach ($data['lines'] as $line) {
            $lines[] = [
                'id' => (int) $line['id'],
                'counted_qty' => isset($line['counted_qty']) ? (string) $line['counted_qty'] : null,
                'reason_code_id' => isset($line['reason_code_id']) ? (int) $line['reason_code_id'] : null,
            ];
        }

        return $lines;
    }

    private function scope(StockCount $count): string
    {
        $warehouse = $count->warehouse->code ?? '';

        return $count->location !== null ? $count->location->code : "{$warehouse} · whole warehouse";
    }

    private function ensureCompany(StockCount $count): void
    {
        abort_unless($count->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
