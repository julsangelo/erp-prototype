<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\ItemType;
use App\Inventory\Enums\RecostMode;
use App\Inventory\Enums\RecostStatus;
use App\Inventory\Enums\RecostTrigger;
use App\Inventory\Format;
use App\Inventory\Recost\RecostService;
use App\Inventory\Valuation\VarianceAccounts;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\RecostJob;
use App\Models\RecostJobItem;
use App\Models\RecostJobLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounting > Recost jobs (RC-2 adds maker-checker posting).
 * Viewing needs inventory.costs.view or inventory.recost.run; costs are masked without inventory.costs.view.
 * Building, refreshing and discarding need inventory.recost.run; posting needs inventory.recost.post.
 */
class RecostJobController extends Controller
{
    use InventoryPages;

    public function __construct(private readonly RecostService $recost) {}

    public function index(Request $request): Response
    {
        $this->authorizeView();

        $companyId = Company::current()->id;
        $page = $this->pageFilters($request);
        $status = RecostStatus::tryFrom($this->queryString($request, 'status'))->value ?? '';
        $trigger = RecostTrigger::tryFrom($this->queryString($request, 'trigger'))->value ?? '';
        $search = $this->queryString($request, 'search');
        $pattern = '%'.$search.'%';
        $costs = $this->canSeeCosts();
        $jobs = RecostJob::query()
            ->with(['maker:id,name', 'items.item:id,sku,name', 'triggerDocument:id,number'])
            ->withCount('lines')
            ->where('company_id', $companyId)
            ->when($status !== '', fn (Builder $query) => $query->where('status', $status))
            ->when($trigger !== '', fn (Builder $query) => $query->where('trigger', $trigger))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('number', $pattern)
                ->orWhereHas('items.item', fn (Builder $item) => $item->whereLike('sku', $pattern)->orWhereLike('name', $pattern))
                ->orWhereHas('triggerDocument', fn (Builder $document) => $document->whereLike('number', $pattern))
                ->orWhereHas('lines.stockMove.document', fn (Builder $document) => $document->whereLike('number', $pattern))))
            ->orderByDesc('id')
            ->paginate($page['per_page'], ['*'], 'page', $page['page']);
        $counts = RecostJob::query()->where('company_id', $companyId)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return Inertia::render('inventory/recost/index', [
            'filters' => ['status' => $status, 'trigger' => $trigger, 'search' => $search],
            'statuses' => array_map(fn (RecostStatus $case): array => ['value' => $case->value, 'label' => $case->label()], RecostStatus::cases()),
            'triggers' => array_map(fn (RecostTrigger $case): array => ['value' => $case->value, 'label' => $case->label()], RecostTrigger::cases()),
            'counts' => [
                'preview' => (int) ($counts[RecostStatus::Preview->value] ?? 0),
                'queued' => (int) ($counts[RecostStatus::Queued->value] ?? 0),
                'failed' => (int) ($counts[RecostStatus::Failed->value] ?? 0),
                'cancelled' => (int) ($counts[RecostStatus::Cancelled->value] ?? 0),
            ],
            'settingOn' => InventorySetting::recostMode() === RecostMode::Queue,
            'jobs' => $jobs->through(fn (RecostJob $job): array => [
                'id' => $job->id,
                'number' => $job->number,
                'status' => $job->status->value,
                'status_label' => $job->status->label(),
                'trigger' => $job->trigger->label(),
                'trigger_document' => $job->triggerDocument->number ?? null,
                'from_date' => $job->from_date->format('d M Y'),
                'items' => $this->itemsLabel($job),
                'item_count' => $job->items->count(),
                'moves' => (int) $job->getAttribute('lines_count'),
                'value_difference' => $costs && $job->value_difference !== null ? $this->signed($job->value_difference) : null,
                'maker' => $this->userName($job->maker),
                'created' => $job->created_at?->format('d M Y H:i'),
                'failure_message' => $job->failure_message,
            ]),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('inventory.recost.run');

        $companyId = Company::current()->id;
        $horizon = InventorySetting::current()->recost_horizon_days;
        $today = CarbonImmutable::today();

        return Inertia::render('inventory/recost/create', [
            'items' => Item::query()
                ->where('company_id', $companyId)
                ->where('type', ItemType::Stockable)
                ->orderBy('sku')
                ->get(['id', 'sku', 'name', 'costing_method', 'category_id'])
                ->map(fn (Item $item): array => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'costing' => $item->costing_method->label(),
                    'moving_average' => $item->costing_method === CostingMethod::MovingAverage,
                ])->values()->all(),
            'categories' => ItemCategory::query()->where('company_id', $companyId)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (ItemCategory $category): array => ['value' => (string) $category->id, 'label' => "{$category->code} · {$category->name}"])->values()->all(),
            'horizonDays' => $horizon,
            'earliest' => $today->subDays($horizon)->toDateString(),
            'today' => $today->toDateString(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('inventory.recost.run');

        $data = $request->validate([
            'from_date' => ['required', 'date_format:Y-m-d'],
            'item_ids' => ['nullable', 'array', 'max:1000'],
            'item_ids.*' => ['integer', 'distinct'],
            'category_id' => ['nullable', 'integer'],
        ], [
            'from_date.required' => 'Enter the from-date.',
            'from_date.date_format' => 'Enter the from-date as YYYY-MM-DD.',
            'item_ids.array' => 'Pick the items to recost.',
            'item_ids.*.integer' => 'Pick valid items.',
            'item_ids.*.distinct' => 'List each item once.',
            'category_id.integer' => 'Pick a valid category.',
        ]);

        $itemIds = $this->resolveItems(array_values(array_map('intval', (array) ($data['item_ids'] ?? []))), isset($data['category_id']) ? (int) $data['category_id'] : null);

        if ($itemIds === []) {
            throw ValidationException::withMessages(['item_ids' => 'Pick at least one item, or a category that has items.']);
        }

        $job = $this->recost->createManual($this->actor($request), $itemIds, CarbonImmutable::parse($data['from_date']));
        Inertia::flash('message', $this->outcome($job, 'Built'));

        return to_route('accounting.recost.show', $job);
    }

    public function show(RecostJob $job): Response
    {
        $this->authorizeView();
        $this->ensureCompany($job);

        $costs = $this->canSeeCosts();
        $job->load(['maker:id,name', 'poster:id,name', 'canceller:id,name', 'triggerDocument:id,number', 'items.item.baseUom']);
        $lines = $job->lines()
            ->with(['item:id,sku,name,base_uom_id', 'item.baseUom', 'stockMove.document', 'stockMove.toLocation', 'productionOrder:id,number,status'])
            ->orderBy('item_id')
            ->orderBy('move_date')
            ->orderBy('id')
            ->get();
        $money = fn (string|BigDecimal|null $value): ?string => $costs && $value !== null ? Format::money($value) : null;
        $cost = fn (string|BigDecimal|null $value): ?string => $costs && $value !== null ? Format::cost($value) : null;
        $frozen = InventorySetting::current()->stock_frozen_until;

        return Inertia::render('inventory/recost/show', [
            'job' => [
                'id' => $job->id,
                'number' => $job->number,
                'status' => $job->status->value,
                'status_label' => $job->status->label(),
                'open' => $job->status->isOpen(),
                'trigger' => $job->trigger->label(),
                'trigger_document' => $job->triggerDocument->number ?? null,
                'from_date' => $job->from_date->format('d M Y'),
                'maker' => $this->userName($job->maker),
                'posted_by' => $this->userName($job->poster),
                'posted_at' => $job->posted_at?->format('d M Y H:i'),
                'can_post' => Gate::allows('inventory.recost.post') && $job->status === RecostStatus::Preview && $job->maker_id !== auth()->id(),
                'created' => $job->created_at?->format('d M Y H:i'),
                'previewed_at' => $job->previewed_at?->format('d M Y H:i'),
                'move_watermark' => $job->move_watermark,
                'value_difference' => $costs && $job->value_difference !== null ? $this->signed($job->value_difference) : null,
                'failure_message' => $job->failure_message,
                'cancel_reason' => $job->cancel_reason,
                'cancelled_by' => $job->canceller->name ?? null,
                'cancelled_at' => $job->cancelled_at?->format('d M Y H:i'),
            ],
            'frozenUntil' => $frozen?->format('d M Y'),
            'catchUpDate' => $frozen?->copy()->addDay()->format('d M Y'),
            'items' => $job->items->sortBy(fn (RecostJobItem $row): string => $row->item->sku ?? '')->values()->map(function (RecostJobItem $row) use ($money, $cost, $lines): array {
                $uom = $row->item?->baseUom;
                $difference = $row->new_value !== null && $row->old_value !== null ? BigDecimal::of($row->new_value)->minus($row->old_value) : null;

                return [
                    'id' => $row->id,
                    'sku' => $row->item->sku ?? '',
                    'name' => $row->item->name ?? '',
                    'uom' => $uom->symbol ?? '',
                    'qty_on_hand' => $row->qty_on_hand === null ? null : Format::qty($row->qty_on_hand, $uom->rounding_precision ?? 4),
                    'old_average' => $cost($row->old_average),
                    'new_average' => $cost($row->new_average),
                    'old_value' => $money($row->old_value),
                    'new_value' => $money($row->new_value),
                    'difference' => $difference === null ? null : ($money($difference) === null ? null : $this->signed($difference)),
                    'moves_replayed' => $row->moves_replayed,
                    'affected' => $lines->where('item_id', $row->item_id)->whereNotNull('stock_move_id')->count(),
                    'skip_reason' => $row->skip_reason,
                    'nothing_to_recost' => $row->skip_reason === RecostService::NOTHING_TO_RECOST,
                    'open' => $row->open,
                ];
            })->all(),
            'lines' => $lines->map(fn (RecostJobLine $line): array => $this->lineRow($line, $money, $cost))->values()->all(),
            'gl' => $this->glImpact($lines, $costs),
        ]);
    }

    public function refresh(RecostJob $job): RedirectResponse
    {
        Gate::authorize('inventory.recost.run');
        $this->ensureCompany($job);

        $job = $this->recost->refresh($job);
        Inertia::flash('message', $this->outcome($job, 'Refreshed'));

        return to_route('accounting.recost.show', $job);
    }

    public function post(Request $request, RecostJob $job): RedirectResponse
    {
        Gate::authorize('inventory.recost.post');
        $this->ensureCompany($job);

        $job = $this->recost->post($job, $this->actor($request));
        Inertia::flash('message', "Posted {$job->number}. Valuation is updated and journal entries are pending GL posting.");

        return to_route('accounting.recost.show', $job);
    }

    public function discard(Request $request, RecostJob $job): RedirectResponse
    {
        Gate::authorize('inventory.recost.run');
        $this->ensureCompany($job);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'reason.required' => 'Enter a reason for discarding the job.',
            'reason.max' => 'Keep the reason under 500 characters.',
        ]);

        $job = $this->recost->discard($job, $this->actor($request), (string) $data['reason']);
        Inertia::flash('message', "Discarded {$job->number}. It stays in the log; its items are free for a new job.");

        return to_route('accounting.recost.show', $job);
    }

    private function authorizeView(): void
    {
        abort_unless(Gate::any(['inventory.costs.view', 'inventory.recost.run']), 403);
    }

    /**
     * Picked items plus the stock items of the category and its sub-categories, in this company.
     *
     * @param  list<int>  $itemIds
     * @return list<int>
     */
    private function resolveItems(array $itemIds, ?int $categoryId): array
    {
        $companyId = Company::current()->id;
        $categories = [];

        if ($categoryId !== null) {
            $level = ItemCategory::query()->where('company_id', $companyId)->whereKey($categoryId)->pluck('id')->all();

            while ($level !== [] && count($categories) < 1000) {
                $categories = [...$categories, ...$level];
                $level = ItemCategory::query()->whereIn('parent_id', $level)->whereNotIn('id', $categories)->pluck('id')->all();
            }
        }

        return array_values(Item::query()
            ->where('company_id', $companyId)
            ->where('type', ItemType::Stockable)
            ->where(fn (Builder $query) => $query->whereIn('id', $itemIds === [] ? [0] : $itemIds)
                ->when($categories !== [], fn (Builder $query) => $query->orWhereIn('category_id', $categories)))
            ->orderBy('sku')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * @param  \Closure(string|BigDecimal|null): (string|null)  $money
     * @param  \Closure(string|BigDecimal|null): (string|null)  $cost
     * @return array<string, mixed>
     */
    private function lineRow(RecostJobLine $line, \Closure $money, \Closure $cost): array
    {
        $item = $line->item;
        $uom = $item?->baseUom;
        $document = $line->stockMove?->document;
        $order = $line->productionOrder;
        $difference = BigDecimal::of($line->difference);
        $counter = $difference->isNegative() ? $line->credit_account : $line->debit_account;
        $what = match (true) {
            $line->isResidual() => 'Rounding residual of the replay',
            $order !== null => "Issue to {$order->number}",
            $document !== null => $document->doc_type->label().' · '.$this->locationLabel($line->stockMove->toLocation),
            default => '—',
        };

        return [
            'id' => $line->id,
            'sku' => $item->sku ?? '',
            'date' => $line->move_date->format('d M Y'),
            'document' => $document?->number,
            'document_id' => $document?->id,
            'what' => $what,
            'order_status' => $order === null ? null : $order->status->label(),
            'order_closed' => $order !== null && $order->status === ProductionOrderStatus::Closed,
            'qty' => $line->isResidual() ? null : Format::qty($line->qty, $uom->rounding_precision ?? 4).' '.($uom->symbol ?? ''),
            'old_unit_cost' => $line->isResidual() ? null : $cost($line->old_unit_cost),
            'new_unit_cost' => $line->isResidual() ? null : $cost($line->new_unit_cost),
            'difference' => $money($difference) === null ? null : $this->signed($difference),
            'corrected_to' => trim($counter.' '.VarianceAccounts::name($counter)),
            'debit_account' => $line->debit_account,
            'credit_account' => $line->credit_account,
            'entry_date' => $line->entry_date->format('d M Y'),
            'frozen' => $line->frozen,
            'residual' => $line->isResidual(),
        ];
    }

    /**
     * GL impact by account: debit and credit totals and the entry dates.
     *
     * @param  Collection<int, RecostJobLine>  $lines
     * @return array{rows: list<array{account: string, name: string, debit: string|null, credit: string|null, dates: string}>, debit: string|null, credit: string|null}
     */
    private function glImpact(Collection $lines, bool $costs): array
    {
        /** @var array<string, array{debit: BigDecimal, credit: BigDecimal, dates: array<string, string>}> $accounts */
        $accounts = [];
        $total = BigDecimal::zero();

        foreach ($lines as $line) {
            $amount = BigDecimal::of($line->difference)->abs();
            $date = $line->entry_date->format('d M').($line->frozen ? ' · catch-up' : '');
            $total = $total->plus($amount);

            foreach (['debit' => $line->debit_account, 'credit' => $line->credit_account] as $side => $account) {
                $accounts[$account] ??= ['debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero(), 'dates' => []];
                $accounts[$account][$side] = $accounts[$account][$side]->plus($amount);
                $accounts[$account]['dates'][$line->entry_date->toDateString().$date] = $date;
            }
        }

        $rows = [];

        foreach ($accounts as $account => $sums) {
            ksort($sums['dates']);
            $rows[] = [
                'account' => (string) $account,
                'name' => VarianceAccounts::name((string) $account),
                'debit' => $costs && ! $sums['debit']->isZero() ? Format::money($sums['debit']) : null,
                'credit' => $costs && ! $sums['credit']->isZero() ? Format::money($sums['credit']) : null,
                'dates' => implode(', ', array_values($sums['dates'])),
            ];
        }

        return [
            'rows' => $rows,
            'debit' => $costs ? Format::money($total) : null,
            'credit' => $costs ? Format::money($total) : null,
        ];
    }

    private function itemsLabel(RecostJob $job): string
    {
        $first = $job->items->first()?->item;

        if ($first === null) {
            return '—';
        }

        $more = $job->items->count() - 1;

        return "{$first->sku} {$first->name}".($more > 0 ? " +{$more} more" : '');
    }

    private function signed(string|BigDecimal $value): string
    {
        $decimal = BigDecimal::of($value);

        return ($decimal->isPositive() ? '+' : '').Format::money($decimal);
    }

    private function outcome(RecostJob $job, string $verb): string
    {
        return $job->status === RecostStatus::Failed
            ? "{$job->number} failed: {$job->failure_message}"
            : "{$verb} the preview of {$job->number}.";
    }

    private function ensureCompany(RecostJob $job): void
    {
        abort_unless($job->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
