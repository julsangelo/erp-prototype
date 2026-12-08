<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SaveSupplierRequest;
use App\Models\Company;
use App\Models\Location;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Decimal;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RecordStatus;
use App\Purchasing\Enums\VatStatus;
use App\Purchasing\EwtCode;
use App\Purchasing\PurchasableItemOptions;
use App\Purchasing\SubcontractService;
use App\Purchasing\SupplierPriceList;
use App\Support\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupplierController extends Controller
{
    private const array PAGE_SIZES = [10, 20, 30, 40, 50];

    private const array STATUSES = ['active', 'archived', 'all'];

    /** Fields compared for the activity log. */
    private const array AUDITED = [
        'code', 'name', 'trade_name', 'tin', 'vat_status', 'address', 'city', 'contact_person', 'email', 'phone',
        'default_ewt_atc', 'default_ewt_rate', 'service_ewt_atc', 'service_ewt_rate', 'payment_terms_days',
        'currency', 'match_mode', 'qty_tolerance_pct', 'price_tolerance_pct', 'price_tolerance_amount',
        'default_line_type', 'is_preferred', 'is_subcontractor', 'notes', 'status',
    ];

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('purchasing.orders.view');

        $filters = $this->filters($request);
        $pattern = '%'.$filters['search'].'%';
        $suppliers = $this->companySuppliers()
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereLike('name', $pattern)
                    ->orWhereLike('code', $pattern)
                    ->orWhereLike('trade_name', $pattern)
                    ->orWhereLike('tin', $pattern),
            ))
            ->orderByDesc('is_preferred')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($suppliers->currentPage() > $suppliers->lastPage()) {
            return to_route('purchasing.suppliers.index', [...$filters, 'page' => $suppliers->lastPage()]);
        }

        $counts = $this->companySuppliers()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return Inertia::render('purchasing/suppliers/index', [
            'filters' => $filters,
            'pageSizes' => self::PAGE_SIZES,
            'suppliers' => $suppliers->through($this->listRow(...)),
            'statusCounts' => [
                'active' => (int) ($counts[RecordStatus::Active->value] ?? 0),
                'archived' => (int) ($counts[RecordStatus::Archived->value] ?? 0),
                'all' => (int) $counts->sum(),
            ],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('purchasing.suppliers.manage');

        $settings = PurchasingSetting::current();

        return Inertia::render('purchasing/suppliers/form', [
            'supplier' => null,
            'defaults' => [
                'match_mode' => $settings->default_match_mode->value,
                'qty_tolerance_pct' => Decimal::trim($settings->qty_tolerance_pct),
                'price_tolerance_pct' => Decimal::trim($settings->price_tolerance_pct),
                'price_tolerance_amount' => Decimal::trim($settings->price_tolerance_amount),
            ],
            'options' => $this->options(),
        ]);
    }

    public function store(SaveSupplierRequest $request): RedirectResponse
    {
        $actor = $request->user();
        $supplier = new Supplier($request->supplierAttributes());
        $supplier->company_id = Company::current()->id;
        $supplier->status = RecordStatus::Active;
        $supplier->created_by = $actor instanceof User ? $actor->id : null;
        $supplier->updated_by = $supplier->created_by;
        DB::transaction(function () use ($supplier): void {
            $this->save($supplier);
            $this->syncSubcontractLocation($supplier);
        }, attempts: 3);

        ActivityLogger::record('supplier.created', $supplier, "Created supplier {$supplier->name}.", [
            'after' => $this->auditSnapshot($supplier->refresh()),
        ]);

        Inertia::flash('message', 'Supplier created.');

        return to_route('purchasing.suppliers.show', $supplier);
    }

    public function show(Supplier $supplier): Response
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureCompany($supplier);

        $settings = PurchasingSetting::current();
        $tolerance = $supplier->effectiveTolerance($settings);
        $showPrices = $settings->enabled(PurchasingFeature::SupplierPriceLists) && Gate::allows('purchasing.prices.view');
        $canManage = Gate::allows('purchasing.suppliers.manage');

        return Inertia::render('purchasing/suppliers/show', [
            'prices' => $showPrices ? SupplierPriceList::rows($supplier) : null,
            'priceOptions' => $showPrices && $canManage && ! $supplier->isArchived()
                ? ['items' => PurchasableItemOptions::all(), 'multiCurrency' => $settings->enabled(PurchasingFeature::MultiCurrency), 'currency' => $supplier->currency]
                : null,
            'supplier' => [
                ...$this->formValues($supplier),
                'id' => $supplier->id,
                'status' => $supplier->status->value,
                'status_label' => $supplier->status->label(),
                'vat_status_label' => $supplier->vat_status->label(),
                'match_mode_label' => $supplier->match_mode->label(),
                'default_line_type_label' => $supplier->default_line_type->label(),
                'default_ewt_label' => $supplier->default_ewt_atc === null ? null : (EwtCode::CODES[$supplier->default_ewt_atc][0] ?? null),
                'service_ewt_label' => $supplier->service_ewt_atc === null ? null : (EwtCode::CODES[$supplier->service_ewt_atc][0] ?? null),
                'created_at' => $supplier->created_at?->toDateString(),
                'subcontract_location' => $settings->enabled(PurchasingFeature::Subcontracting) && $supplier->subcontract_location_id !== null
                    ? Location::query()->whereKey($supplier->subcontract_location_id)->value('code')
                    : null,
                'tolerance' => [
                    'qty_pct' => (string) Decimal::trim($tolerance['qty_pct']),
                    'price_pct' => (string) Decimal::trim($tolerance['price_pct']),
                    'price_amount' => (string) Decimal::trim($tolerance['price_amount']),
                    'from_settings' => $tolerance['from_settings'],
                ],
            ],
        ]);
    }

    public function edit(Supplier $supplier): Response
    {
        Gate::authorize('purchasing.suppliers.manage');
        $this->ensureCompany($supplier);

        $settings = PurchasingSetting::current();

        return Inertia::render('purchasing/suppliers/form', [
            'supplier' => [...$this->formValues($supplier), 'id' => $supplier->id, 'status' => $supplier->status->value],
            'defaults' => [
                'match_mode' => $settings->default_match_mode->value,
                'qty_tolerance_pct' => Decimal::trim($settings->qty_tolerance_pct),
                'price_tolerance_pct' => Decimal::trim($settings->price_tolerance_pct),
                'price_tolerance_amount' => Decimal::trim($settings->price_tolerance_amount),
            ],
            'options' => $this->options(),
        ]);
    }

    public function update(SaveSupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        $this->ensureCompany($supplier);
        $actor = $request->user();

        $supplier = DB::transaction(function () use ($request, $supplier, $actor): Supplier {
            $supplier = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditSnapshot($supplier);

            $wasSubcontractor = $supplier->is_subcontractor;
            $supplier->fill($request->supplierAttributes());
            $supplier->updated_by = $actor instanceof User ? $actor->id : null;

            if ($wasSubcontractor && ! $supplier->is_subcontractor) {
                app(SubcontractService::class)->assertCanUnflag($supplier);
            }

            $this->save($supplier);
            $this->syncSubcontractLocation($supplier);

            $after = $this->auditSnapshot($supplier->refresh());

            $changed = array_keys(array_filter($after, fn (mixed $value, string $field): bool => $before[$field] !== $value, ARRAY_FILTER_USE_BOTH));

            if ($changed !== []) {
                ActivityLogger::record('supplier.updated', $supplier, "Updated supplier {$supplier->name}.", [
                    'before' => array_intersect_key($before, array_flip($changed)),
                    'after' => array_intersect_key($after, array_flip($changed)),
                ]);
            }

            return $supplier;
        }, attempts: 3);

        Inertia::flash('message', 'Supplier saved.');

        return to_route('purchasing.suppliers.show', $supplier);
    }

    public function archive(Request $request, Supplier $supplier): RedirectResponse
    {
        Gate::authorize('purchasing.suppliers.manage');
        $this->ensureCompany($supplier);
        $actor = $request->user();

        $archived = DB::transaction(function () use ($supplier, $actor): bool {
            $supplier = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();

            if ($supplier->isArchived()) {
                return false;
            }

            $supplier->status = RecordStatus::Archived;
            $supplier->updated_by = $actor instanceof User ? $actor->id : null;
            $supplier->save();

            ActivityLogger::record('supplier.archived', $supplier, "Archived supplier {$supplier->name}.", [
                'before' => ['status' => RecordStatus::Active->value],
                'after' => ['status' => RecordStatus::Archived->value],
            ]);

            return true;
        }, attempts: 3);

        Inertia::flash('message', $archived ? 'Supplier archived. It can no longer be picked on new documents.' : 'Supplier is already archived.');

        return to_route('purchasing.suppliers.show', $supplier);
    }

    /** @return Builder<Supplier> */
    private function companySuppliers(): Builder
    {
        return Supplier::query()->where('company_id', Company::current()->id);
    }

    private function ensureCompany(Supplier $supplier): void
    {
        abort_unless($supplier->company_id === Company::current()->id, 404);
    }

    /** A flagged subcontractor gets its subcontractor location (idempotent); nothing happens with the toggle off. */
    private function syncSubcontractLocation(Supplier $supplier): void
    {
        if ($supplier->is_subcontractor && PurchasingSetting::current()->enabled(PurchasingFeature::Subcontracting)) {
            app(SubcontractService::class)->ensureLocation($supplier);
        }
    }

    private function save(Supplier $supplier): void
    {
        try {
            $supplier->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Another supplier already uses this code.']);
        }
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

        return [
            'search' => is_string($search) ? Str::substr(trim($search), 0, 254) : '',
            'status' => in_array($status, self::STATUSES, true) ? $status : 'active',
            'per_page' => in_array($pageSize, self::PAGE_SIZES, true) ? $pageSize : self::PAGE_SIZES[0],
            'page' => $page ?: 1,
        ];
    }

    /**
     * @return array{id: int, code: string, name: string, trade_name: string|null, tin: string|null, vat_status_label: string, city: string|null, payment_terms_days: int, currency: string, match_mode_label: string, default_line_type_label: string, is_preferred: bool, status: string, status_label: string}
     */
    private function listRow(Supplier $supplier): array
    {
        return [
            'id' => $supplier->id,
            'code' => $supplier->code,
            'name' => $supplier->name,
            'trade_name' => $supplier->trade_name,
            'tin' => $supplier->tin,
            'vat_status_label' => $supplier->vat_status->label(),
            'city' => $supplier->city,
            'payment_terms_days' => $supplier->payment_terms_days,
            'currency' => $supplier->currency,
            'match_mode_label' => $supplier->match_mode->shortLabel(),
            'default_line_type_label' => $supplier->default_line_type->label(),
            'is_preferred' => $supplier->is_preferred,
            'is_subcontractor' => $supplier->is_subcontractor,
            'status' => $supplier->status->value,
            'status_label' => $supplier->status->label(),
        ];
    }

    /** @return array<string, string|int|bool|null> */
    private function formValues(Supplier $supplier): array
    {
        return [
            'code' => $supplier->code,
            'name' => $supplier->name,
            'trade_name' => $supplier->trade_name,
            'tin' => $supplier->tin,
            'vat_status' => $supplier->vat_status->value,
            'address' => $supplier->address,
            'city' => $supplier->city,
            'contact_person' => $supplier->contact_person,
            'email' => $supplier->email,
            'phone' => $supplier->phone,
            'default_ewt_atc' => $supplier->default_ewt_atc,
            'default_ewt_rate' => Decimal::trim($supplier->default_ewt_rate),
            'service_ewt_atc' => $supplier->service_ewt_atc,
            'service_ewt_rate' => Decimal::trim($supplier->service_ewt_rate),
            'payment_terms_days' => $supplier->payment_terms_days,
            'currency' => $supplier->currency,
            'match_mode' => $supplier->match_mode->value,
            'qty_tolerance_pct' => Decimal::trim($supplier->qty_tolerance_pct),
            'price_tolerance_pct' => Decimal::trim($supplier->price_tolerance_pct),
            'price_tolerance_amount' => Decimal::trim($supplier->price_tolerance_amount),
            'default_line_type' => $supplier->default_line_type->value,
            'is_preferred' => $supplier->is_preferred,
            'is_subcontractor' => $supplier->is_subcontractor,
            'notes' => $supplier->notes,
        ];
    }

    /** @return array<string, string|int|bool|null> */
    private function auditSnapshot(Supplier $supplier): array
    {
        $values = [...$this->formValues($supplier), 'status' => $supplier->status->value];

        return array_intersect_key($values, array_flip(self::AUDITED));
    }

    /**
     * @return array{vatStatuses: list<array{value: string, label: string}>, matchModes: list<array{value: string, label: string}>, lineTypes: list<array{value: string, label: string}>, ewtCodes: list<array{code: string, label: string, rate: string}>}
     */
    private function options(): array
    {
        return [
            'vatStatuses' => array_map(fn (VatStatus $status): array => ['value' => $status->value, 'label' => $status->label()], VatStatus::cases()),
            'matchModes' => array_map(fn (MatchMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()], MatchMode::cases()),
            'lineTypes' => array_map(fn (LineType $type): array => ['value' => $type->value, 'label' => $type->label()], array_filter(LineType::cases(), fn (LineType $type): bool => $type !== LineType::Subcontract)),
            'ewtCodes' => array_map(fn (array $code): array => [...$code, 'rate' => (string) Decimal::trim($code['rate'])], EwtCode::all()),
        ];
    }
}
