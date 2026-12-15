<?php

namespace App\Http\Controllers\Purchasing;

use App\Approvals\ApprovalService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SavePurchaseRequestRequest;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Department;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\PurchasingSetting;
use App\Models\User;
use App\Purchasing\Decimal;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RecordStatus;
use App\Purchasing\PurchasableItemOptions;
use App\Purchasing\PurchaseRequestService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseRequestController extends Controller
{
    private const array PAGE_SIZES = [10, 20, 30, 40, 50];

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('purchasing.requests.view');

        $filters = $this->filters($request);
        $pattern = '%'.$filters['search'].'%';
        $requests = $this->companyRequests()
            ->with(['requester:id,name', 'department:id,name'])
            ->withCount('lines')
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->whereLike('number', $pattern))
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($requests->currentPage() > $requests->lastPage()) {
            return to_route('purchasing.requests.index', [...$filters, 'page' => $requests->lastPage()]);
        }

        $counts = $this->companyRequests()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $statusCounts = ['all' => (int) $counts->sum()];

        foreach (PurchaseRequestStatus::cases() as $status) {
            $statusCounts[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        $showPrices = Gate::allows('purchasing.prices.view');
        $ids = $requests->getCollection()->map(fn (PurchaseRequest $row): int => $row->id)->all();
        $totals = $showPrices ? $this->totals($ids) : [];
        $orders = $this->ordersByRequest($ids);

        return Inertia::render('purchasing/requests/index', [
            'filters' => $filters,
            'pageSizes' => self::PAGE_SIZES,
            'canViewPrices' => $showPrices,
            'statuses' => array_map(
                fn (PurchaseRequestStatus $status): array => ['value' => $status->value, 'label' => $status->label()],
                PurchaseRequestStatus::cases(),
            ),
            'statusCounts' => $statusCounts,
            'requests' => $requests->through(fn (PurchaseRequest $row): array => [
                'id' => $row->id,
                'number' => $row->number,
                'source_label' => $row->source->label(),
                'requested_by' => $row->requester?->name,
                'department' => $row->department?->name,
                'line_count' => (int) $row->getAttribute('lines_count'),
                'est_value' => $showPrices ? (string) Decimal::trim($totals[$row->id] ?? '0') : null,
                'needed_by' => $row->needed_by?->toDateString(),
                'orders' => array_values($orders[$row->id] ?? []),
                'status' => $row->status->value,
                'status_label' => $row->status->label(),
            ]),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('purchasing.requests.create');

        return $this->page(null);
    }

    public function store(SavePurchaseRequestRequest $request, PurchaseRequestService $service): RedirectResponse
    {
        $purchaseRequest = $service->createDraft($request->headerInput(), $request->lineInput(), $this->actor($request));

        Inertia::flash('message', "Purchase request {$purchaseRequest->number} saved as a draft.");

        return to_route('purchasing.requests.show', $purchaseRequest);
    }

    public function show(PurchaseRequest $purchaseRequest): Response
    {
        Gate::authorize('purchasing.requests.view');
        $this->ensureCompany($purchaseRequest);

        return $this->page($purchaseRequest);
    }

    public function update(SavePurchaseRequestRequest $request, PurchaseRequest $purchaseRequest, PurchaseRequestService $service): RedirectResponse
    {
        $this->ensureCompany($purchaseRequest);
        $service->updateDraft(
            $purchaseRequest,
            $request->headerInput(),
            $request->lineInput(),
            $this->actor($request),
            keepBlankCosts: ! Gate::allows('purchasing.prices.view'),
        );

        Inertia::flash('message', 'Purchase request saved.');

        return to_route('purchasing.requests.show', $purchaseRequest);
    }

    public function submit(Request $request, PurchaseRequest $purchaseRequest, PurchaseRequestService $service): RedirectResponse
    {
        Gate::authorize('purchasing.requests.create');
        $this->ensureCompany($purchaseRequest);
        $service->submit($purchaseRequest, $this->actor($request));

        Inertia::flash('message', "{$purchaseRequest->number} submitted for approval.");

        return to_route('purchasing.requests.show', $purchaseRequest);
    }

    public function cancel(Request $request, PurchaseRequest $purchaseRequest, PurchaseRequestService $service): RedirectResponse
    {
        Gate::authorize('purchasing.requests.create');
        $this->ensureCompany($purchaseRequest);
        $service->cancel($purchaseRequest, $this->actor($request));

        Inertia::flash('message', "{$purchaseRequest->number} cancelled.");

        return to_route('purchasing.requests.show', $purchaseRequest);
    }

    private function page(?PurchaseRequest $purchaseRequest): Response
    {
        $departments = Department::query()
            ->where('company_id', Company::current()->id)
            ->where('status', RecordStatus::Active)
            ->orderBy('name')
            ->get()
            ->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name])
            ->all();

        // A new request starts in the department of the person raising it (Settings > Departments).
        $user = request()->user();
        $userDepartmentId = $purchaseRequest === null && $user instanceof User ? $user->department_id : null;
        $defaultDepartmentId = in_array($userDepartmentId, array_column($departments, 'id'), true) ? $userDepartmentId : null;

        $isDraft = $purchaseRequest === null || $purchaseRequest->isDraft();

        return Inertia::render('purchasing/requests/show', [
            'request' => $purchaseRequest === null ? null : $this->detail($purchaseRequest),
            'options' => [
                'items' => $isDraft ? PurchasableItemOptions::all() : [],
                'departments' => $departments,
                'default_department_id' => $defaultDepartmentId,
            ],
            'steps' => $purchaseRequest === null ? [] : $this->timeline($purchaseRequest),
            'can' => [
                'view_prices' => Gate::allows('purchasing.prices.view'),
                'update' => $isDraft && Gate::allows('purchasing.requests.create'),
                'submit' => $purchaseRequest !== null && $purchaseRequest->isDraft() && Gate::allows('purchasing.requests.create'),
                'cancel' => $purchaseRequest !== null
                    && in_array($purchaseRequest->status, [PurchaseRequestStatus::Draft, PurchaseRequestStatus::ForApproval, PurchaseRequestStatus::Approved], true)
                    && Gate::allows('purchasing.requests.create'),
                'create_po' => $purchaseRequest !== null
                    && $purchaseRequest->status === PurchaseRequestStatus::Approved
                    && Gate::allows('purchasing.orders.create')
                    && Gate::allows('purchasing.requests.view'),
                'request_quotes' => $purchaseRequest !== null
                    && $purchaseRequest->status === PurchaseRequestStatus::Approved
                    && Gate::allows('purchasing.rfq.manage')
                    && PurchasingSetting::current()->enabled(PurchasingFeature::Rfq),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function detail(PurchaseRequest $purchaseRequest): array
    {
        $purchaseRequest->load(['lines.item', 'lines.uom', 'requester:id,name', 'department:id,name']);
        $approver = $purchaseRequest->approved_by === null ? null : User::query()->find($purchaseRequest->approved_by);
        $lineOrders = $this->ordersByLine($purchaseRequest->lines->pluck('id')->all());
        $prices = Gate::allows('purchasing.prices.view');

        return [
            'id' => $purchaseRequest->id,
            'number' => $purchaseRequest->number,
            'status' => $purchaseRequest->status->value,
            'status_label' => $purchaseRequest->status->label(),
            'source' => $purchaseRequest->source->value,
            'source_label' => $purchaseRequest->source->label(),
            'department_id' => $purchaseRequest->department_id,
            'department' => $purchaseRequest->department?->name,
            'needed_by' => $purchaseRequest->needed_by?->toDateString(),
            'notes' => $purchaseRequest->notes,
            'requested_by' => $purchaseRequest->requester?->name,
            'approved_by' => $approver?->name,
            'approved_at' => $purchaseRequest->approved_at?->toDateString(),
            'rejection_comment' => $purchaseRequest->rejection_comment,
            'est_total' => $prices ? (string) Decimal::trim($purchaseRequest->estimatedTotal()) : null,
            'orders' => array_values($this->ordersByRequest([$purchaseRequest->id])[$purchaseRequest->id] ?? []),
            'lines' => $purchaseRequest->lines->map(fn (PurchaseRequestLine $line): array => [
                'id' => $line->id,
                'item_id' => $line->item_id,
                'item_label' => $line->item === null ? '' : $line->item->sku.' '.$line->item->name,
                'qty' => (string) Decimal::trim($line->qty),
                'uom_id' => $line->uom_id,
                'uom_symbol' => $line->uom->symbol,
                'needed_by' => $line->needed_by?->toDateString(),
                'est_unit_cost' => $prices ? Decimal::trim($line->est_unit_cost) : null,
                'amount' => ! $prices || $line->est_unit_cost === null
                    ? null
                    : (string) Decimal::trim((string) BigDecimal::of($line->qty)->multipliedBy($line->est_unit_cost)->toScale(4, RoundingMode::HalfUp)),
                'source_type' => $line->source_type,
                'source_id' => $line->source_id,
                'notes' => $line->notes,
                'orders' => $lineOrders[$line->id] ?? [],
            ])->all(),
        ];
    }

    /** @return list<array{step: int, role_name: string|null, approver_name: string|null, status: string, status_label: string, acted_at: string|null, comment: string|null}> */
    private function timeline(PurchaseRequest $purchaseRequest): array
    {
        return array_values(app(ApprovalService::class)->steps($purchaseRequest)->map(fn (ApprovalStep $step): array => [
            'step' => $step->step,
            'role_name' => $step->targetLabel(),
            'approver_name' => $step->approver?->name,
            'status' => $step->status->value,
            'status_label' => $step->status->label(),
            'acted_at' => $step->acted_at?->toIso8601String(),
            'comment' => $step->comment,
        ])->all());
    }

    /**
     * Estimated value per request for the listed ids.
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    private function totals(array $ids): array
    {
        $totals = [];

        foreach (PurchaseRequestLine::query()->whereIn('request_id', $ids)->get(['request_id', 'qty', 'est_unit_cost']) as $line) {
            if ($line->est_unit_cost === null) {
                continue;
            }

            $amount = BigDecimal::of($line->qty)->multipliedBy($line->est_unit_cost)->toScale(4, RoundingMode::HalfUp);
            $totals[$line->request_id] = (string) BigDecimal::of($totals[$line->request_id] ?? '0')->plus($amount);
        }

        return $totals;
    }

    /**
     * Non-cancelled purchase orders per request line.
     *
     * @param  array<int, int>  $lineIds
     * @return array<int, list<array{id: int, number: string}>>
     */
    private function ordersByLine(array $lineIds): array
    {
        $map = [];

        foreach (PurchaseOrderLine::query()
            ->whereIn('request_line_id', $lineIds)
            ->whereHas('order', fn (Builder $order) => $order->where('status', '!=', PurchaseOrderStatus::Cancelled))
            ->with('order:id,number')
            ->get(['id', 'purchase_order_id', 'request_line_id']) as $line) {
            if ($line->order !== null && $line->request_line_id !== null) {
                $map[$line->request_line_id][$line->order->id] = ['id' => $line->order->id, 'number' => $line->order->number];
            }
        }

        return array_map(array_values(...), $map);
    }

    /**
     * Distinct non-cancelled purchase orders per request.
     *
     * @param  array<int, int>  $requestIds
     * @return array<int, array<int, array{id: int, number: string}>>
     */
    private function ordersByRequest(array $requestIds): array
    {
        $lineRequest = PurchaseRequestLine::query()->whereIn('request_id', $requestIds)->pluck('request_id', 'id')->all();
        $map = [];

        foreach ($this->ordersByLine(array_keys($lineRequest)) as $lineId => $orders) {
            foreach ($orders as $order) {
                $map[$lineRequest[$lineId]][$order['id']] = $order;
            }
        }

        foreach ($map as &$orders) {
            usort($orders, fn (array $a, array $b): int => strcmp($a['number'], $b['number']));
        }

        return $map;
    }

    /** @return Builder<PurchaseRequest> */
    private function companyRequests(): Builder
    {
        return PurchaseRequest::query()->where('company_id', Company::current()->id);
    }

    private function ensureCompany(PurchaseRequest $purchaseRequest): void
    {
        abort_unless($purchaseRequest->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return array{search: string, status: string, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $search = $request->query('search');
        $status = $request->query('status');
        $pageSize = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, max(self::PAGE_SIZES))],
        ]);
        $statuses = [...array_map(fn (PurchaseRequestStatus $case): string => $case->value, PurchaseRequestStatus::cases()), 'all'];

        return [
            'search' => is_string($search) ? Str::substr(trim($search), 0, 254) : '',
            'status' => in_array($status, $statuses, true) ? (string) $status : 'all',
            'per_page' => in_array($pageSize, self::PAGE_SIZES, true) ? $pageSize : self::PAGE_SIZES[0],
            'page' => $page ?: 1,
        ];
    }
}
