<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SavePurchaseOrderRequest;
use App\Inventory\Format;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\PurchaseOrderPresenter;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseRequestConversion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PurchaseOrderController extends Controller
{
    private const array PAGE_SIZES = [10, 20, 30, 40, 50];

    /** Statuses that count as open: approved and not yet billed or closed. */
    private const array OPEN = ['approved', 'sent', 'partially_received', 'received'];

    public function __construct(
        private readonly PurchaseOrderService $orders,
        private readonly PurchaseOrderPresenter $presenter,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('purchasing.orders.view');

        $filters = $this->filters($request);
        $orders = $this->filteredQuery($filters)
            ->with(['supplier:id,name', 'lines:id,purchase_order_id,line_type,qty_ordered,qty_received,amount'])
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($orders->currentPage() > $orders->lastPage()) {
            return to_route('purchasing.orders.index', [...$filters, 'page' => $orders->lastPage()]);
        }

        $counts = $this->filteredQuery([...$filters, 'status' => 'all'])
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $tabs = [['value' => 'all', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (PurchaseOrderStatus::cases() as $status) {
            $tabs[] = ['value' => $status->value, 'label' => $status->label(), 'count' => (int) ($counts[$status->value] ?? 0)];
        }

        $stockLines = PurchasingSetting::current()->enabled(PurchasingFeature::StockLines);
        $showPrices = $this->showPrices();
        $dropshipOn = PurchasingSetting::current()->enabled(PurchasingFeature::Dropship);

        return Inertia::render('purchasing/orders/index', [
            'filters' => $filters,
            'pageSizes' => self::PAGE_SIZES,
            'statusTabs' => $tabs,
            'canViewPrices' => $showPrices,
            'kpis' => $this->kpis($showPrices),
            'suppliers' => Supplier::query()
                ->where('company_id', Company::current()->id)
                ->whereIn('id', PurchaseOrder::query()->where('company_id', Company::current()->id)->select('supplier_id'))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name])
                ->values()->all(),
            'lineTypes' => array_values(array_map(
                fn (LineType $type): array => ['value' => $type->value, 'label' => $type->label()],
                array_filter(LineType::cases(), fn (LineType $type): bool => $stockLines || $type !== LineType::Stock),
            )),
            'orders' => $orders->through(fn (PurchaseOrder $order): array => $this->listRow($order, $showPrices, $dropshipOn)),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('purchasing.orders.view');

        $query = $this->filteredQuery($this->filters($request))
            ->with(['supplier:id,name', 'lines:id,purchase_order_id,line_type,qty_ordered,qty_received,amount']);
        $showPrices = $this->showPrices();

        return response()->streamDownload(function () use ($query, $showPrices): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            // Money columns only for people who may see purchase prices.
            $money = $showPrices ? ['Total incl. VAT', 'EWT', 'Net payable'] : [];
            fputcsv($out, ['PO', 'Revision', 'Supplier', 'Ordered', 'Expected', 'Line types', 'Currency', ...$money, 'Received', 'Status'], escape: '');

            foreach ($query->lazyByIdDesc(500) as $order) {
                $row = $this->listRow($order, $showPrices);
                $amounts = $showPrices ? [
                    (string) BigDecimal::of($order->total)->toScale(2, RoundingMode::HalfUp),
                    (string) BigDecimal::of($order->ewt_amount)->toScale(2, RoundingMode::HalfUp),
                    (string) BigDecimal::of($order->net_payable)->toScale(2, RoundingMode::HalfUp),
                ] : [];
                fputcsv($out, array_map($this->neutraliseFormula(...), [
                    $order->number,
                    (string) $order->revision,
                    $row['supplier'],
                    $row['order_date'],
                    $row['expected_date'] ?? '',
                    $row['line_types'],
                    $order->currency,
                    ...$amounts,
                    $row['received'] ?? '',
                    $row['status_label'],
                ]), escape: '');
            }

            fclose($out);
        }, 'purchase-orders-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * New purchase order; with ?request=ID[&lines=1,2][&supplier_id=N] it is prefilled from the open
     * lines of an approved purchase request.
     */
    public function create(Request $request, PurchaseRequestConversion $conversion): Response|RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');

        $requestId = filter_var($request->query('request'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($requestId === false) {
            return Inertia::render('purchasing/orders/form', $this->presenter->form(null, 'create'));
        }

        Gate::authorize('purchasing.requests.view');

        $purchaseRequest = PurchaseRequest::query()->where('company_id', Company::current()->id)->findOrFail($requestId);

        if (! $conversion->isConvertible($purchaseRequest)) {
            Inertia::flash('message', "Only approved purchase requests can be converted; {$purchaseRequest->number} is {$purchaseRequest->status->label()}.");

            return to_route('purchasing.requests.show', $purchaseRequest);
        }

        $lineIds = $request->query('lines');
        $only = is_string($lineIds) && $lineIds !== ''
            ? array_values(array_filter(array_map(intval(...), explode(',', $lineIds)), fn (int $id): bool => $id > 0))
            : null;
        $supplierId = filter_var($request->query('supplier_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $supplier = $supplierId === false ? null : Supplier::query()->where('company_id', Company::current()->id)->find($supplierId);
        $prefill = $conversion->prefill($purchaseRequest, $only, $supplier);

        if ($prefill['lines'] === []) {
            Inertia::flash('message', "{$purchaseRequest->number} has no open lines to order.");

            return to_route('purchasing.requests.show', $purchaseRequest);
        }

        return Inertia::render('purchasing/orders/form', [
            ...$this->presenter->form(null, 'create'),
            'prefill' => $prefill,
        ]);
    }

    public function store(SavePurchaseOrderRequest $request): RedirectResponse
    {
        $order = $this->orders->createDraft($this->actor($request), $request->orderData());

        Inertia::flash('message', "Purchase order {$order->number} saved as draft.");

        return to_route('purchasing.orders.show', $order);
    }

    public function show(PurchaseOrder $order): Response
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureCompany($order);

        return Inertia::render('purchasing/orders/show', $this->presenter->show($order));
    }

    /**
     * Edit a draft, or (for a sent order) prepare an amendment with the same form.
     */
    public function edit(PurchaseOrder $order): Response|RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($order);

        if ($order->isDraft()) {
            return Inertia::render('purchasing/orders/form', $this->presenter->form($order, 'edit'));
        }

        if ($order->isAmendable() && ! $order->hasPendingAmendment()) {
            return Inertia::render('purchasing/orders/form', $this->presenter->form($order, 'amend'));
        }

        Inertia::flash('message', $order->hasPendingAmendment()
            ? "Amendment Rev {$order->pending_revision} is still waiting for approval."
            : "{$order->status->label()} purchase orders cannot be edited.");

        return to_route('purchasing.orders.show', $order);
    }

    public function update(SavePurchaseOrderRequest $request, PurchaseOrder $order): RedirectResponse
    {
        $this->ensureCompany($order);
        $this->orders->updateDraft($order, $this->actor($request), $request->orderData());

        Inertia::flash('message', 'Purchase order saved.');

        return to_route('purchasing.orders.show', $order);
    }

    public function submit(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($order);
        $this->orders->submit($order, $this->actor($request));

        Inertia::flash('message', "Purchase order {$order->number} sent for approval.");

        return to_route('purchasing.orders.show', $order);
    }

    public function send(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('purchasing.orders.send');
        $this->ensureCompany($order);
        $this->orders->send($order, $this->actor($request));

        Inertia::flash('message', "Purchase order {$order->number} marked as sent to the supplier.");

        return to_route('purchasing.orders.show', $order);
    }

    public function cancel(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($order);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'reason.required' => 'Give a reason for cancelling.',
            'reason.max' => 'Keep the reason under 500 characters.',
        ]);

        $this->orders->cancel($order, $this->actor($request), (string) $validated['reason']);

        Inertia::flash('message', "Purchase order {$order->number} cancelled.");

        return to_route('purchasing.orders.show', $order);
    }

    public function amend(SavePurchaseOrderRequest $request, PurchaseOrder $order): RedirectResponse
    {
        $this->ensureCompany($order);
        $note = $request->validated('change_note');
        $revision = $this->orders->amend($order, $this->actor($request), $request->orderData(), is_string($note) ? $note : null);

        Inertia::flash('message', "Amendment Rev {$revision->revision} sent for approval. The order is unchanged until it is approved.");

        return to_route('purchasing.orders.show', $order);
    }

    private function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function ensureCompany(PurchaseOrder $order): void
    {
        abort_unless($order->company_id === Company::current()->id, 404);
    }

    /** @return array{search: string, status: string, supplier: int|null, line_type: string, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $search = $request->query('search');
        $status = $request->query('status');
        $lineType = $request->query('line_type');
        $supplier = filter_var($request->query('supplier'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $pageSize = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, max(self::PAGE_SIZES))],
        ]);

        return [
            'search' => is_string($search) ? Str::substr(trim($search), 0, 100) : '',
            'status' => is_string($status) && PurchaseOrderStatus::tryFrom($status) !== null ? $status : 'all',
            'supplier' => $supplier === false ? null : $supplier,
            'line_type' => is_string($lineType) && LineType::tryFrom($lineType) !== null ? $lineType : '',
            'per_page' => in_array($pageSize, self::PAGE_SIZES, true) ? $pageSize : self::PAGE_SIZES[0],
            'page' => $page ?: 1,
        ];
    }

    /**
     * @param  array{search: string, status: string, supplier: int|null, line_type: string}  $filters
     * @return Builder<PurchaseOrder>
     */
    private function filteredQuery(array $filters): Builder
    {
        $pattern = '%'.$filters['search'].'%';

        return PurchaseOrder::query()
            ->where('company_id', Company::current()->id)
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['supplier'] !== null, fn (Builder $query) => $query->where('supplier_id', $filters['supplier']))
            ->when($filters['line_type'] !== '', fn (Builder $query) => $query->whereHas('lines', fn (Builder $lines) => $lines->where('line_type', $filters['line_type'])))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereLike('number', $pattern)
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->whereLike('name', $pattern))
                    ->orWhereHas('lines', fn (Builder $lines) => $lines->whereLike('description', $pattern)
                        ->orWhereHas('item', fn (Builder $item) => $item->whereLike('sku', $pattern)->orWhereLike('name', $pattern))),
            ));
    }

    /**
     * The total is null without purchasing.prices.view; the received % stays (it reveals no amount).
     *
     * @return array{id: int, number: string, revision: int, supplier: string, order_date: string, expected_date: string|null, line_types: string, currency: string, total: string|null, received: string|null, status: string, status_label: string, pending_amendment: bool, is_dropship: bool}
     */
    private function listRow(PurchaseOrder $order, bool $showPrices, bool $dropship = false): array
    {
        $types = [];
        $ordered = BigDecimal::zero();
        $received = BigDecimal::zero();

        foreach ($order->lines as $line) {
            $types[$line->line_type->value] = $line->line_type->label();
            $ordered = $ordered->plus($line->amount);
            $received = $received->plus($this->receivedValue($line));
        }

        $types = array_values(array_intersect_key(
            array_combine(array_map(fn (LineType $type): string => $type->value, LineType::cases()), array_map(fn (LineType $type): string => $type->label(), LineType::cases())),
            $types,
        ));

        return [
            'id' => $order->id,
            'number' => $order->number,
            'revision' => $order->revision,
            'supplier' => $order->supplier->name ?? '—',
            'order_date' => $order->order_date->toDateString(),
            'expected_date' => $order->expected_date?->toDateString(),
            'line_types' => implode(', ', $types),
            'currency' => $order->currency,
            'total' => $showPrices ? Format::money($order->total) : null,
            'received' => $order->status === PurchaseOrderStatus::Cancelled || $ordered->isZero()
                ? null
                : $received->multipliedBy(100)->dividedBy($ordered, 0, RoundingMode::Down).'%',
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'pending_amendment' => $order->pending_revision !== null,
            'is_dropship' => $order->is_dropship && $dropship,
        ];
    }

    private function receivedValue(PurchaseOrderLine $line): BigDecimal
    {
        $ordered = BigDecimal::of($line->qty_ordered);

        if ($ordered->isZero()) {
            return BigDecimal::zero();
        }

        $received = BigDecimal::of($line->qty_received);
        $received = $received->isGreaterThan($ordered) ? $ordered : $received;

        return BigDecimal::of($line->amount)->multipliedBy($received)->dividedBy($ordered, 4, RoundingMode::HalfUp);
    }

    /**
     * Money tiles are in pesos (order amounts × fx rate) and null without purchasing.prices.view.
     *
     * @return array{open_count: int, open_value: string|null, waiting_count: int, oldest_waiting_days: int|null, late_count: int, grni_value: string|null, grni_count: int}
     */
    private function kpis(bool $showPrices): array
    {
        $companyId = Company::current()->id;
        $base = fn (): Builder => PurchaseOrder::query()->where('company_id', $companyId);
        $openValue = BigDecimal::zero();

        foreach ($base()->whereIn('status', self::OPEN)->get(['total', 'fx_rate']) as $order) {
            $openValue = $openValue->plus(BigDecimal::of($order->total)->multipliedBy($order->fx_rate));
        }

        $oldest = $base()->where('status', PurchaseOrderStatus::ForApproval)->min('submitted_at');
        $grniValue = BigDecimal::zero();
        $grniOrders = [];

        $orders = $base()->whereNotIn('status', ['cancelled', 'closed']);
        $rates = (clone $orders)->pluck('fx_rate', 'id');
        $lines = PurchaseOrderLine::query()
            ->whereIn('purchase_order_id', $orders->select('id'))
            ->whereRaw('qty_received - qty_returned_credit > qty_invoiced')
            ->get(['id', 'purchase_order_id', 'qty_received', 'qty_returned_credit', 'qty_invoiced', 'unit_price']);

        foreach ($lines as $line) {
            $rate = (string) ($rates[$line->purchase_order_id] ?? '1');
            $grniValue = $grniValue->plus($line->netReceived()->minus($line->qty_invoiced)->multipliedBy($line->unit_price)->multipliedBy($rate));
            $grniOrders[$line->purchase_order_id] = true;
        }

        return [
            'open_count' => $base()->whereIn('status', self::OPEN)->count(),
            'open_value' => $showPrices ? Format::money($openValue) : null,
            'waiting_count' => $base()->where('status', PurchaseOrderStatus::ForApproval)->count(),
            'oldest_waiting_days' => is_string($oldest) ? (int) now()->startOfDay()->diffInDays(Carbon::parse($oldest)->startOfDay(), true) : null,
            'late_count' => $base()
                ->whereIn('status', [PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived])
                ->whereDate('expected_date', '<', now()->toDateString())
                ->count(),
            'grni_value' => $showPrices ? Format::money($grniValue) : null,
            'grni_count' => count($grniOrders),
        ];
    }

    /** Cells starting with = + - @ are prefixed so spreadsheets do not run them as formulas. */
    private function neutraliseFormula(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
