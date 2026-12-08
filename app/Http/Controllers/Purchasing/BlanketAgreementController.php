<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\BlanketAgreement;
use App\Models\Company;
use App\Models\User;
use App\Purchasing\BlanketAgreementPresenter;
use App\Purchasing\BlanketAgreementService;
use App\Purchasing\Enums\BlanketAgreementStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Blanket agreements. Every action first checks its permission, then that the blanket_agreements feature is on (404 when off).
 */
class BlanketAgreementController extends Controller
{
    private const int PAGE_SIZE = 20;

    public function __construct(
        private readonly BlanketAgreementService $agreements,
        private readonly BlanketAgreementPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeRead();

        $status = $request->query('status');
        $status = is_string($status) && BlanketAgreementStatus::tryFrom($status) !== null ? $status : 'all';
        $base = BlanketAgreement::query()->where('company_id', Company::current()->id);
        $counts = (clone $base)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $tabs = [['value' => 'all', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (BlanketAgreementStatus::cases() as $case) {
            $tabs[] = ['value' => $case->value, 'label' => $case->label(), 'count' => (int) ($counts[$case->value] ?? 0)];
        }

        $agreements = (clone $base)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->with(['supplier:id,name', 'lines.item:id,sku'])
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        return Inertia::render('purchasing/agreements/index', [
            'status' => $status,
            'statusTabs' => $tabs,
            'canManage' => Gate::allows('purchasing.agreements.manage'),
            'agreements' => $agreements->through(fn (BlanketAgreement $agreement): array => $this->presenter->row($agreement)),
        ]);
    }

    public function create(): Response
    {
        $this->authorizeManage();

        return Inertia::render('purchasing/agreements/form', $this->presenter->form(null));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage();
        $agreement = $this->agreements->create($this->actor($request), $this->validated($request));

        Inertia::flash('message', "Blanket agreement {$agreement->number} saved as a draft.");

        return to_route('purchasing.agreements.show', $agreement);
    }

    public function show(BlanketAgreement $agreement): Response
    {
        $this->authorizeRead();
        $this->ensureCompany($agreement);

        return Inertia::render('purchasing/agreements/show', $this->presenter->show($agreement));
    }

    public function edit(BlanketAgreement $agreement): Response|RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($agreement);

        if ($agreement->status !== BlanketAgreementStatus::Draft) {
            Inertia::flash('message', 'Only draft agreements can be edited.');

            return to_route('purchasing.agreements.show', $agreement);
        }

        return Inertia::render('purchasing/agreements/form', $this->presenter->form($agreement));
    }

    public function update(Request $request, BlanketAgreement $agreement): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($agreement);
        $this->agreements->update($agreement, $this->actor($request), $this->validated($request));

        Inertia::flash('message', 'Blanket agreement saved.');

        return to_route('purchasing.agreements.show', $agreement);
    }

    public function activate(Request $request, BlanketAgreement $agreement): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($agreement);
        $this->agreements->activate($agreement, $this->actor($request));

        Inertia::flash('message', "{$agreement->number} is active. Purchase orders can now call it off.");

        return to_route('purchasing.agreements.show', $agreement);
    }

    public function close(Request $request, BlanketAgreement $agreement): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($agreement);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Give a reason for closing.',
            'reason.max' => 'Keep the reason under 500 characters.',
        ]);
        $this->agreements->close($agreement, $this->actor($request), (string) $data['reason']);

        Inertia::flash('message', "{$agreement->number} closed.");

        return to_route('purchasing.agreements.show', $agreement);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'supplier_id' => ['required', 'integer'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['required', 'date_format:Y-m-d'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*' => ['array'],
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.uom_id' => ['nullable', 'integer'],
            'lines.*.qty_agreed' => ['required', 'numeric', 'gt:0', 'max:99999999999999', 'decimal:0,4'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,6'],
            'lines.*.min_call_off_qty' => ['nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,4'],
            'lines.*.overrun_pct' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
        ], [
            'supplier_id.required' => 'Choose a supplier.',
            'valid_from.required' => 'Enter the first day of the agreement.',
            'valid_to.required' => 'Enter the last day of the agreement.',
            'lines.required' => 'Add at least one line.',
            'lines.min' => 'Add at least one line.',
            'lines.*.qty_agreed.required' => 'Enter the agreed quantity.',
            'lines.*.qty_agreed.gt' => 'Enter an agreed quantity above zero.',
            'lines.*.unit_price.required' => 'Enter the agreed unit price.',
        ]);
    }

    private function authorizeRead(): void
    {
        Gate::allowIf(Gate::any(['purchasing.agreements.manage', 'purchasing.orders.view']));
        $this->ensureEnabled();
    }

    private function authorizeManage(): void
    {
        Gate::authorize('purchasing.agreements.manage');
        $this->ensureEnabled();
    }

    private function ensureEnabled(): void
    {
        abort_unless($this->presenter->enabled(), 404);
    }

    private function ensureCompany(BlanketAgreement $agreement): void
    {
        abort_unless($agreement->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
