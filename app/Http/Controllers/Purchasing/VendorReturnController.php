<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\VendorReturn;
use App\Purchasing\Enums\ReturnSettlement;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Purchasing\VendorReturnPresenter;
use App\Purchasing\VendorReturnService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Returns to vendor. Every action first checks its permission, then that the vendor_returns feature is on (404 when off).
 */
class VendorReturnController extends Controller
{
    private const int PAGE_SIZE = 20;

    public function __construct(
        private readonly VendorReturnService $returns,
        private readonly VendorReturnPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        Gate::allowIf(Gate::any(['purchasing.returns.manage', 'purchasing.orders.view']));
        $this->ensureEnabled();

        $status = $request->query('status');
        $status = is_string($status) && VendorReturnStatus::tryFrom($status) !== null ? $status : 'all';
        $prices = $this->presenter->showPrices();
        $base = VendorReturn::query()->where('company_id', Company::current()->id);
        $counts = (clone $base)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $tabs = [['value' => 'all', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (VendorReturnStatus::cases() as $case) {
            $tabs[] = ['value' => $case->value, 'label' => $case->label(), 'count' => (int) ($counts[$case->value] ?? 0)];
        }

        $returns = (clone $base)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->with(['supplier:id,name', 'order:id,number'])
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        return Inertia::render('purchasing/returns/index', [
            'status' => $status,
            'statusTabs' => $tabs,
            'canViewPrices' => $prices,
            'returns' => $returns->through(fn (VendorReturn $return): array => $this->presenter->row($return, $prices)),
        ]);
    }

    public function create(PurchaseOrder $order): Response|RedirectResponse
    {
        Gate::authorize('purchasing.returns.manage');
        $this->ensureEnabled();
        $this->ensureCompany($order->company_id);

        if ($this->returns->returnable($order) === []) {
            Inertia::flash('message', "Nothing on {$order->number} can be returned: no posted goods receipt line has qty left.");

            return to_route('purchasing.orders.show', $order);
        }

        return Inertia::render('purchasing/returns/create', $this->presenter->create($order));
    }

    public function store(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('purchasing.returns.manage');
        $this->ensureEnabled();
        $this->ensureCompany($order->company_id);

        $validated = $request->validate([
            'settlement' => ['required', Rule::enum(ReturnSettlement::class)],
            'reason' => ['required', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'max:200'],
            'lines.*.stock_document_line_id' => ['required', 'integer'],
            'lines.*.qty' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'lines.*.from_location_id' => ['nullable', 'integer'],
            'lines.*.reason_code_id' => ['nullable', 'integer', Rule::exists('reason_codes', 'id')->where('company_id', $order->company_id)],
        ], [
            'settlement.required' => 'Choose how the supplier settles the return.',
            'reason.required' => 'Give a reason for the return.',
            'lines.*.qty.gt' => 'Enter a qty above zero, or leave it blank to skip the line.',
        ]);

        $lines = [];

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $validated['lines'];

        foreach ($rows as $line) {
            if (! isset($line['qty']) || trim((string) $line['qty']) === '') {
                continue;
            }

            $lines[] = [
                'stock_document_line_id' => (int) $line['stock_document_line_id'],
                'qty' => trim((string) $line['qty']),
                'from_location_id' => isset($line['from_location_id']) ? (int) $line['from_location_id'] : null,
                'reason_code_id' => isset($line['reason_code_id']) ? (int) $line['reason_code_id'] : null,
            ];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Enter a qty to return on at least one line.']);
        }

        $return = $this->returns->create($order, $this->actor($request), [
            'settlement' => (string) $validated['settlement'],
            'reason' => (string) $validated['reason'],
            'lines' => $lines,
        ]);

        Inertia::flash('message', "Return {$return->number} saved as a draft. Submit it for approval.");

        return to_route('purchasing.returns.show', $return);
    }

    public function show(VendorReturn $vendorReturn): Response
    {
        Gate::allowIf(Gate::any(['purchasing.returns.manage', 'purchasing.orders.view']));
        $this->ensureEnabled();
        $this->ensureCompany($vendorReturn->company_id);

        return Inertia::render('purchasing/returns/show', $this->presenter->show($vendorReturn));
    }

    public function submit(Request $request, VendorReturn $vendorReturn): RedirectResponse
    {
        $this->authorizeManage($vendorReturn);
        $this->returns->submit($vendorReturn, $this->actor($request));

        Inertia::flash('message', "Return {$vendorReturn->number} sent for approval.");

        return to_route('purchasing.returns.show', $vendorReturn);
    }

    public function ship(Request $request, VendorReturn $vendorReturn): RedirectResponse
    {
        $this->authorizeManage($vendorReturn);
        Gate::authorize('inventory.documents.post');
        $this->returns->ship($vendorReturn, $this->actor($request));

        Inertia::flash('message', "Return {$vendorReturn->number} shipped back.");

        return to_route('purchasing.returns.show', $vendorReturn);
    }

    public function cancel(Request $request, VendorReturn $vendorReturn): RedirectResponse
    {
        $this->authorizeManage($vendorReturn);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Give a reason for cancelling.']);
        $this->returns->cancel($vendorReturn, $this->actor($request), (string) $validated['reason']);

        Inertia::flash('message', "Return {$vendorReturn->number} cancelled.");

        return to_route('purchasing.returns.show', $vendorReturn);
    }

    public function refunded(Request $request, VendorReturn $vendorReturn): RedirectResponse
    {
        $this->authorizeManage($vendorReturn);
        $this->returns->markRefunded($vendorReturn, $this->actor($request));

        Inertia::flash('message', "Return {$vendorReturn->number} marked refunded.");

        return to_route('purchasing.returns.show', $vendorReturn);
    }

    private function authorizeManage(VendorReturn $return): void
    {
        Gate::authorize('purchasing.returns.manage');
        $this->ensureEnabled();
        $this->ensureCompany($return->company_id);
    }

    private function ensureEnabled(): void
    {
        abort_unless($this->presenter->enabled(), 404);
    }

    private function ensureCompany(int $companyId): void
    {
        abort_unless($companyId === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
