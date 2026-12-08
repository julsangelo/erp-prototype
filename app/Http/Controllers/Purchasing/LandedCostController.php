<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\LandedCost;
use App\Models\User;
use App\Purchasing\Enums\ChargeTreatment;
use App\Purchasing\Enums\ChargeType;
use App\Purchasing\Enums\LandedCostKind;
use App\Purchasing\Enums\LandedCostStatus;
use App\Purchasing\Enums\SplitMethod;
use App\Purchasing\LandedCostPresenter;
use App\Purchasing\LandedCostService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * @phpstan-import-type SaveInput from LandedCostService
 *
 * Import shipments (SHP) and landed costs (LC). Every action first checks its permission, then that the
 * imports_landed_cost feature is on (404 when off).
 */
class LandedCostController extends Controller
{
    private const int PAGE_SIZE = 20;

    public function __construct(
        private readonly LandedCostService $landedCosts,
        private readonly LandedCostPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        Gate::allowIf(Gate::any(['purchasing.orders.view', 'inventory.costs.view']));
        $this->ensureEnabled();

        $kind = LandedCostKind::tryFrom((string) $request->query('kind', 'import')) ?? LandedCostKind::Import;
        $status = $request->query('status');
        $status = is_string($status) && LandedCostStatus::tryFrom($status) !== null ? $status : 'all';
        $prices = $this->presenter->showPrices();
        $base = LandedCost::query()->where('company_id', Company::current()->id);
        $kinds = (clone $base)->selectRaw('kind, count(*) as aggregate')->groupBy('kind')->pluck('aggregate', 'kind');
        $counts = (clone $base)->where('kind', $kind->value)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $tabs = [['value' => 'all', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (LandedCostStatus::cases() as $case) {
            $tabs[] = ['value' => $case->value, 'label' => $case->label(), 'count' => (int) ($counts[$case->value] ?? 0)];
        }

        $rows = (clone $base)
            ->where('kind', $kind->value)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        return Inertia::render('purchasing/landed-costs/index', [
            'kind' => $kind->value,
            'kindTabs' => array_map(fn (LandedCostKind $case): array => ['value' => $case->value, 'label' => $case->label().'s', 'count' => (int) ($kinds[$case->value] ?? 0)], LandedCostKind::cases()),
            'status' => $status,
            'statusTabs' => $tabs,
            'canViewPrices' => $prices,
            'canCreate' => Gate::allows('purchasing.orders.create'),
            'landedCosts' => $rows->through(fn (LandedCost $landedCost): array => $this->presenter->row($landedCost, $prices)),
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureEnabled();

        $kind = LandedCostKind::tryFrom((string) $request->query('kind', 'import')) ?? LandedCostKind::Import;
        $order = filter_var($request->query('order'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return Inertia::render('purchasing/landed-costs/form', $this->presenter->form(null, $kind->value, $order === false ? null : $order));
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureEnabled();

        $landedCost = $this->landedCosts->save(null, $this->actor($request), $this->validated($request, true));

        Inertia::flash('message', "{$landedCost->number} saved as a draft. Review where the cost goes, then post it.");

        return to_route('purchasing.landed-costs.show', $landedCost);
    }

    public function show(Request $request, LandedCost $landedCost): Response
    {
        Gate::allowIf(Gate::any(['purchasing.orders.view', 'inventory.costs.view']));
        $this->ensureEnabled();
        $this->ensureCompany($landedCost);

        return Inertia::render('purchasing/landed-costs/show', $this->presenter->show($landedCost, $request->user() instanceof User ? $request->user() : null));
    }

    public function edit(LandedCost $landedCost): Response|RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureEnabled();
        $this->ensureCompany($landedCost);

        if ($landedCost->status !== LandedCostStatus::Draft) {
            Inertia::flash('message', "{$landedCost->number} is {$landedCost->status->label()} and can no longer be edited.");

            return to_route('purchasing.landed-costs.show', $landedCost);
        }

        return Inertia::render('purchasing/landed-costs/form', $this->presenter->form($landedCost, $landedCost->kind->value, null));
    }

    public function update(Request $request, LandedCost $landedCost): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureEnabled();
        $this->ensureCompany($landedCost);

        $this->landedCosts->save($landedCost, $this->actor($request), $this->validated($request, false));

        Inertia::flash('message', "{$landedCost->number} saved.");

        return to_route('purchasing.landed-costs.show', $landedCost);
    }

    public function post(Request $request, LandedCost $landedCost): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        Gate::authorize('inventory.costs.view');
        $this->ensureEnabled();
        $this->ensureCompany($landedCost);

        $this->landedCosts->post($landedCost, $this->actor($request));

        Inertia::flash('message', "{$landedCost->number} posted. Stock value is updated.");

        return to_route('purchasing.landed-costs.show', $landedCost);
    }

    public function cancel(Request $request, LandedCost $landedCost): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureEnabled();
        $this->ensureCompany($landedCost);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Give a reason for cancelling.']);
        $this->landedCosts->cancel($landedCost, $this->actor($request), (string) $validated['reason']);

        Inertia::flash('message', "{$landedCost->number} cancelled.");

        return to_route('purchasing.landed-costs.show', $landedCost);
    }

    /**
     * @return SaveInput
     */
    private function validated(Request $request, bool $creating): array
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'kind' => [$creating ? 'required' : 'prohibited', Rule::enum(LandedCostKind::class)],
            'split_method' => ['required', Rule::enum(SplitMethod::class)],
            'posting_date' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.stock_document_line_id' => ['required', 'integer'],
            'lines.*.basis_weight' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'lines.*.basis_volume' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'charges' => ['required', 'array', 'min:1', 'max:50'],
            'charges.*.charge_type' => ['required', Rule::enum(ChargeType::class)],
            'charges.*.supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('company_id', Company::current()->id)],
            'charges.*.description' => ['nullable', 'string', 'max:200'],
            'charges.*.currency' => ['nullable', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'charges.*.fx_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999', 'decimal:0,6'],
            'charges.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'charges.*.treatment' => ['nullable', Rule::enum(ChargeTreatment::class)],
        ], [
            'lines.required' => 'Choose at least one receipt line.',
            'charges.required' => 'Add at least one charge.',
            'charges.*.amount.required' => 'Enter the amount.',
            'charges.*.amount.gt' => 'Enter an amount above zero.',
        ]);

        $opt = fn (mixed $value): ?string => is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        $lines = [];
        $charges = [];

        /** @var list<array<string, mixed>> $rawLines */
        $rawLines = array_values((array) $data['lines']);
        /** @var list<array<string, mixed>> $rawCharges */
        $rawCharges = array_values((array) $data['charges']);

        foreach ($rawLines as $line) {
            $lines[] = [
                'stock_document_line_id' => (int) $line['stock_document_line_id'],
                'basis_weight' => $opt($line['basis_weight'] ?? null),
                'basis_volume' => $opt($line['basis_volume'] ?? null),
            ];
        }

        foreach ($rawCharges as $charge) {
            $charges[] = [
                'charge_type' => (string) $charge['charge_type'],
                'supplier_id' => isset($charge['supplier_id']) ? (int) $charge['supplier_id'] : null,
                'description' => $opt($charge['description'] ?? null),
                'currency' => $opt($charge['currency'] ?? null),
                'fx_rate' => $opt($charge['fx_rate'] ?? null),
                'amount' => (string) $charge['amount'],
                'treatment' => $opt($charge['treatment'] ?? null),
            ];
        }

        $input = [
            'split_method' => (string) $data['split_method'],
            'posting_date' => (string) $data['posting_date'],
            'reference' => $opt($data['reference'] ?? null),
            'notes' => $opt($data['notes'] ?? null),
            'lines' => $lines,
            'charges' => $charges,
        ];

        return $creating ? [...$input, 'kind' => (string) $data['kind']] : $input;
    }

    private function ensureEnabled(): void
    {
        abort_unless($this->presenter->enabled(), 404);
    }

    private function ensureCompany(LandedCost $landedCost): void
    {
        abort_unless($landedCost->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
