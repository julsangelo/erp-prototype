<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SaveSupplierInvoiceRequest;
use App\Inventory\Format;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceLine;
use App\Models\User;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\SupplierInvoicePresenter;
use App\Purchasing\SupplierInvoiceService;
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

class SupplierInvoiceController extends Controller
{
    private const array PAGE_SIZES = [10, 20, 30, 40, 50];

    public function __construct(
        private readonly SupplierInvoiceService $invoices,
        private readonly SupplierInvoicePresenter $presenter,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('purchasing.orders.view');

        $filters = $this->filters($request);
        $invoices = $this->filteredQuery($filters)
            ->with(['supplier:id,name', 'lines.orderLine.order:id,number'])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($invoices->currentPage() > $invoices->lastPage()) {
            return to_route('purchasing.invoices.index', [...$filters, 'page' => $invoices->lastPage()]);
        }

        $counts = $this->filteredQuery([...$filters, 'status' => 'all'])
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $tabs = [['value' => 'all', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (SupplierInvoiceStatus::cases() as $status) {
            $tabs[] = ['value' => $status->value, 'label' => $status->label(), 'count' => (int) ($counts[$status->value] ?? 0)];
        }

        $prices = $this->presenter->showPrices();
        $companyId = Company::current()->id;

        return Inertia::render('purchasing/invoices/index', [
            'filters' => $filters,
            'pageSizes' => self::PAGE_SIZES,
            'statusTabs' => $tabs,
            'canViewPrices' => $prices,
            'suppliers' => Supplier::query()
                ->where('company_id', $companyId)
                ->whereIn('id', SupplierInvoice::query()->where('company_id', $companyId)->select('supplier_id'))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name])
                ->values()->all(),
            'exportDefaults' => ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()],
            'invoices' => $invoices->through(fn (SupplierInvoice $invoice): array => $this->presenter->listRow($invoice, $prices)),
        ]);
    }

    /**
     * New invoice from one or more purchase orders of a supplier: ?orders[]=ID (or ?order=ID). Without
     * orders the page lists purchase orders that can be invoiced.
     */
    public function create(Request $request): Response
    {
        Gate::authorize('purchasing.orders.create');

        $ids = $request->query('orders', $request->query('order', []));
        $ids = is_array($ids) ? $ids : [$ids];
        $ids = array_values(array_filter(array_map(fn ($id): int => is_numeric($id) ? (int) $id : 0, $ids), fn (int $id): bool => $id > 0));

        return Inertia::render('purchasing/invoices/form', $this->presenter->form(null, $ids));
    }

    public function store(SaveSupplierInvoiceRequest $request): RedirectResponse
    {
        $invoice = $this->invoices->create($this->actor($request), $request->invoiceData(), $request->wantsMatch());

        Inertia::flash('message', $this->savedMessage($invoice));

        return to_route('purchasing.invoices.show', $invoice);
    }

    public function show(Request $request, SupplierInvoice $invoice): Response
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureCompany($invoice);

        return Inertia::render('purchasing/invoices/show', $this->presenter->show($invoice, $this->actor($request)));
    }

    public function edit(SupplierInvoice $invoice): Response|RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($invoice);

        if (! $invoice->status->isOpen()) {
            Inertia::flash('message', "{$invoice->status->label()} invoices cannot be edited.");

            return to_route('purchasing.invoices.show', $invoice);
        }

        return Inertia::render('purchasing/invoices/form', $this->presenter->form($invoice, []));
    }

    public function update(SaveSupplierInvoiceRequest $request, SupplierInvoice $invoice): RedirectResponse
    {
        $this->ensureCompany($invoice);
        $invoice = $this->invoices->update($invoice, $this->actor($request), $request->invoiceData(), $request->wantsMatch());

        Inertia::flash('message', $this->savedMessage($invoice));

        return to_route('purchasing.invoices.show', $invoice);
    }

    public function match(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($invoice);
        $invoice = $this->invoices->match($invoice, $this->actor($request));

        Inertia::flash('message', $this->savedMessage($invoice));

        return back();
    }

    public function hold(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($invoice);
        $validated = $request->validate(
            ['reason' => ['required', 'string', 'max:500']],
            ['reason.required' => 'Say why the invoice is on hold.'],
        );
        $this->invoices->hold($invoice, $this->actor($request), (string) $validated['reason']);

        Inertia::flash('message', "{$invoice->number} is on hold.");

        return back();
    }

    public function requestCreditMemo(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($invoice);
        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $note = $validated['note'] ?? null;
        $this->invoices->requestCreditMemo($invoice, $this->actor($request), is_string($note) ? $note : null);

        Inertia::flash('message', "{$invoice->number} stays on hold until the supplier's credit memo arrives.");

        return back();
    }

    public function acceptDifference(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('purchasing.match.override');
        $this->ensureCompany($invoice);
        $this->invoices->acceptDifference($invoice, $this->actor($request));

        Inertia::flash('message', "Difference on {$invoice->number} accepted; the invoice can be posted.");

        return back();
    }

    public function debitMemo(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($invoice);
        $memo = $this->invoices->payAtPoPrice($invoice, $this->actor($request));

        Inertia::flash('message', "{$invoice->number} set to the PO price; debit memo {$memo->number} drafted for {$memo->currency} ".Format::money($memo->total).'.');

        return back();
    }

    public function post(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $this->ensureCompany($invoice);
        $this->invoices->post($invoice, $this->actor($request));

        Inertia::flash('message', "Supplier invoice {$invoice->number} posted.");

        return to_route('purchasing.invoices.show', $invoice);
    }

    public function cancel(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($invoice);
        $this->invoices->cancel($invoice, $this->actor($request), $this->reason($request));

        Inertia::flash('message', "Supplier invoice {$invoice->number} cancelled.");

        return to_route('purchasing.invoices.show', $invoice);
    }

    public function voidInvoice(Request $request, SupplierInvoice $invoice): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $this->ensureCompany($invoice);
        $this->invoices->void($invoice, $this->actor($request), $this->reason($request));

        Inertia::flash('message', "Supplier invoice {$invoice->number} voided; its journal was reversed.");

        return to_route('purchasing.invoices.show', $invoice);
    }

    /**
     * Posted invoice lines with EWT, for outside accounting and BIR Form 2307: one row per line, amounts in pesos.
     */
    public function exportEwt(Request $request): StreamedResponse
    {
        Gate::authorize('accounting.journals.post');

        $from = $this->date($request->query('from')) ?? now()->startOfMonth()->toDateString();
        $to = $this->date($request->query('to')) ?? now()->toDateString();
        $supplier = filter_var($request->query('supplier'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        $lines = SupplierInvoiceLine::query()
            ->whereHas('invoice', fn (Builder $query) => $query
                ->where('company_id', Company::current()->id)
                ->where('status', SupplierInvoiceStatus::Posted)
                ->whereDate('invoice_date', '>=', $from)
                ->whereDate('invoice_date', '<=', $to)
                ->when($supplier !== false, fn (Builder $query) => $query->where('supplier_id', $supplier)))
            ->where('ewt_amount', '>', 0)
            ->with(['invoice.supplier', 'orderLine.order:id,number'])
            ->orderBy('supplier_invoice_id')
            ->orderBy('line_no');

        return response()->streamDownload(function () use ($lines): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['Supplier code', 'Supplier name', 'TIN', 'Supplier invoice no.', 'SI number', 'Invoice date', 'PO number', 'ATC', 'EWT rate %', 'Tax base (PHP)', 'Tax withheld (PHP)', 'Currency', 'FX rate'], escape: '');

            foreach ($lines->lazyById(500) as $line) {
                $invoice = $line->invoice;

                if ($invoice === null) {
                    continue;
                }

                $rate = $invoice->fx_rate;
                fputcsv($out, array_map($this->neutraliseFormula(...), [
                    $invoice->supplier->code ?? '',
                    $invoice->supplier->name ?? '',
                    $invoice->supplier->tin ?? '',
                    $invoice->supplier_invoice_no,
                    $invoice->number,
                    $invoice->invoice_date->toDateString(),
                    $line->orderLine->order->number ?? '',
                    $line->ewt_atc ?? '',
                    (string) Format::raw($line->ewt_rate),
                    (string) BigDecimal::of($line->net_amount)->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp),
                    (string) BigDecimal::of($line->ewt_amount)->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp),
                    $invoice->currency,
                    (string) Format::raw($rate),
                ]), escape: '');
            }

            fclose($out);
        }, "ewt-2307-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function savedMessage(SupplierInvoice $invoice): string
    {
        return match ($invoice->status) {
            SupplierInvoiceStatus::Matched => "{$invoice->number} matches the purchase order and can be posted.",
            SupplierInvoiceStatus::Exception, SupplierInvoiceStatus::OnHold => "{$invoice->number} does not match ({$invoice->exception_type?->label()}). It is on the matching exceptions list.",
            default => "{$invoice->number} saved as draft.",
        };
    }

    private function reason(Request $request): string
    {
        $validated = $request->validate(
            ['reason' => ['required', 'string', 'max:500']],
            ['reason.required' => 'Give a reason.', 'reason.max' => 'Keep the reason under 500 characters.'],
        );

        return (string) $validated['reason'];
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function ensureCompany(SupplierInvoice $invoice): void
    {
        abort_unless($invoice->company_id === Company::current()->id, 404);
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)?->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{search: string, status: string, supplier: int|null, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $search = $request->query('search');
        $status = $request->query('status');
        $supplier = filter_var($request->query('supplier'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $pageSize = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, max(self::PAGE_SIZES))],
        ]);

        return [
            'search' => is_string($search) ? Str::substr(trim($search), 0, 100) : '',
            'status' => is_string($status) && SupplierInvoiceStatus::tryFrom($status) !== null ? $status : 'all',
            'supplier' => $supplier === false ? null : $supplier,
            'per_page' => in_array($pageSize, self::PAGE_SIZES, true) ? $pageSize : self::PAGE_SIZES[0],
            'page' => $page ?: 1,
        ];
    }

    /**
     * @param  array{search: string, status: string, supplier: int|null}  $filters
     * @return Builder<SupplierInvoice>
     */
    private function filteredQuery(array $filters): Builder
    {
        $pattern = '%'.$filters['search'].'%';

        return SupplierInvoice::query()
            ->where('company_id', Company::current()->id)
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['supplier'] !== null, fn (Builder $query) => $query->where('supplier_id', $filters['supplier']))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereLike('number', $pattern)
                    ->orWhereLike('supplier_invoice_no', $pattern)
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->whereLike('name', $pattern))
                    ->orWhereHas('lines.orderLine.order', fn (Builder $order) => $order->whereLike('number', $pattern)),
            ));
    }

    /** Cells starting with = + - @ are prefixed so spreadsheets do not run them as formulas. */
    private function neutraliseFormula(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
