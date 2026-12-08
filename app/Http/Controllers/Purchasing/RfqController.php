<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PurchaseRequest;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\User;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\Enums\RfqStatus;
use App\Purchasing\RfqPresenter;
use App\Purchasing\RfqService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Requests for quotation. Every action first checks its permission, then that the rfq feature is on (404 when off).
 */
class RfqController extends Controller
{
    private const int PAGE_SIZE = 20;

    public function __construct(
        private readonly RfqService $rfqs,
        private readonly RfqPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeRead();

        $status = $request->query('status');
        $status = is_string($status) && RfqStatus::tryFrom($status) !== null ? $status : 'all';
        $base = Rfq::query()->where('company_id', Company::current()->id);
        $counts = (clone $base)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $tabs = [['value' => 'all', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (RfqStatus::cases() as $case) {
            $tabs[] = ['value' => $case->value, 'label' => $case->label(), 'count' => (int) ($counts[$case->value] ?? 0)];
        }

        $rfqs = (clone $base)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->with(['request:id,number', 'lines.item:id,sku', 'quotes'])
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        return Inertia::render('purchasing/rfqs/index', [
            'status' => $status,
            'statusTabs' => $tabs,
            'canManage' => Gate::allows('purchasing.rfq.manage'),
            'rfqs' => $rfqs->through(fn (Rfq $rfq): array => $this->presenter->row($rfq)),
        ]);
    }

    /** New request; with ?request=ID it starts from the open lines of an approved purchase request. */
    public function create(Request $request): Response|RedirectResponse
    {
        $this->authorizeManage();

        $prefill = null;
        $requestId = filter_var($request->query('request'), FILTER_VALIDATE_INT);

        if ($requestId !== false) {
            $purchaseRequest = PurchaseRequest::query()->where('company_id', Company::current()->id)->findOrFail($requestId);

            if ($purchaseRequest->status !== PurchaseRequestStatus::Approved) {
                Inertia::flash('message', "{$purchaseRequest->number} is not approved, so quotations cannot be requested yet.");

                return to_route('purchasing.requests.show', $purchaseRequest);
            }

            $prefill = $this->rfqs->prefill($purchaseRequest);

            if ($prefill['lines'] === []) {
                Inertia::flash('message', "{$purchaseRequest->number} has no open lines to quote.");

                return to_route('purchasing.requests.show', $purchaseRequest);
            }
        }

        return Inertia::render('purchasing/rfqs/form', $this->presenter->form(null, $prefill));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage();
        $rfq = $this->rfqs->create($this->actor($request), $this->validateRfq($request));

        Inertia::flash('message', "Quotation request {$rfq->number} saved as a draft.");

        return to_route('purchasing.rfqs.show', $rfq);
    }

    public function show(Rfq $rfq): Response
    {
        $this->authorizeRead();
        $this->ensureCompany($rfq);

        return Inertia::render('purchasing/rfqs/show', $this->presenter->show($rfq));
    }

    public function edit(Rfq $rfq): Response|RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($rfq);

        if ($rfq->status !== RfqStatus::Draft) {
            Inertia::flash('message', 'Only draft quotation requests can be edited.');

            return to_route('purchasing.rfqs.show', $rfq);
        }

        return Inertia::render('purchasing/rfqs/form', $this->presenter->form($rfq, null));
    }

    public function update(Request $request, Rfq $rfq): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($rfq);
        $this->rfqs->update($rfq, $this->actor($request), $this->validateRfq($request));

        Inertia::flash('message', 'Quotation request saved.');

        return to_route('purchasing.rfqs.show', $rfq);
    }

    public function send(Request $request, Rfq $rfq): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($rfq);
        $this->rfqs->send($rfq, $this->actor($request));

        Inertia::flash('message', "{$rfq->number} marked as sent to the suppliers.");

        return to_route('purchasing.rfqs.show', $rfq);
    }

    public function reply(Request $request, Rfq $rfq, RfqQuote $quote): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($rfq);
        abort_unless($quote->rfq_id === $rfq->id, 404);

        $data = $request->validate([
            'currency' => ['nullable', 'string', 'size:3'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999', 'decimal:0,6'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*' => ['array'],
            'lines.*.rfq_line_id' => ['required', 'integer'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,6'],
            'lines.*.min_qty' => ['nullable', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,4'],
        ]);
        $this->rfqs->recordReply($quote, $this->actor($request), $data);

        Inertia::flash('message', 'Reply recorded.');

        return to_route('purchasing.rfqs.show', $rfq);
    }

    public function decline(Request $request, Rfq $rfq, RfqQuote $quote): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($rfq);
        abort_unless($quote->rfq_id === $rfq->id, 404);
        $this->rfqs->decline($quote, $this->actor($request));

        Inertia::flash('message', 'Recorded as declined.');

        return to_route('purchasing.rfqs.show', $rfq);
    }

    public function close(Request $request, Rfq $rfq): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($rfq);
        $this->rfqs->close($rfq, $this->actor($request));

        Inertia::flash('message', "{$rfq->number} closed to further replies.");

        return to_route('purchasing.rfqs.show', $rfq);
    }

    public function compare(Rfq $rfq): Response
    {
        $this->authorizeRead();
        $this->ensureCompany($rfq);

        return Inertia::render('purchasing/rfqs/compare', $this->presenter->compare($rfq));
    }

    public function export(Rfq $rfq): StreamedResponse
    {
        $this->authorizeRead();
        $this->ensureCompany($rfq);
        $rows = $this->presenter->csv($rfq);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            foreach ($rows as $row) {
                fputcsv($out, $row, ',', '"', '');
            }

            fclose($out);
        }, strtolower($rfq->number).'-comparison.csv', ['Content-Type' => 'text/csv']);
    }

    public function award(Request $request, Rfq $rfq): RedirectResponse
    {
        $this->authorizeManage();
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($rfq);
        $data = $request->validate(['quote_id' => ['required', 'integer']], ['quote_id.required' => 'Choose the supplier to award.']);
        $quote = RfqQuote::query()->where('rfq_id', $rfq->id)->findOrFail((int) $data['quote_id']);
        $order = $this->rfqs->award($rfq, $quote, $this->actor($request));

        Inertia::flash('message', "Awarded to {$quote->supplier?->name}. Draft purchase order {$order->number} created with the quoted prices.");

        return to_route('purchasing.orders.show', $order);
    }

    public function cancel(Request $request, Rfq $rfq): RedirectResponse
    {
        $this->authorizeManage();
        $this->ensureCompany($rfq);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Give a reason for cancelling.',
            'reason.max' => 'Keep the reason under 500 characters.',
        ]);
        $this->rfqs->cancel($rfq, $this->actor($request), (string) $data['reason']);

        Inertia::flash('message', "{$rfq->number} cancelled.");

        return to_route('purchasing.rfqs.show', $rfq);
    }

    /** @return array<string, mixed> */
    private function validateRfq(Request $request): array
    {
        return $request->validate([
            'request_id' => ['nullable', 'integer'],
            'reply_by' => ['nullable', 'date_format:Y-m-d'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'supplier_ids' => ['required', 'array', 'min:1', 'max:30'],
            'supplier_ids.*' => ['integer'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*' => ['array'],
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.request_line_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999999999', 'decimal:0,4'],
            'lines.*.uom_id' => ['nullable', 'integer'],
        ], [
            'supplier_ids.required' => 'Invite at least one supplier.',
            'supplier_ids.min' => 'Invite at least one supplier.',
            'lines.required' => 'Add at least one line.',
            'lines.min' => 'Add at least one line.',
            'lines.*.qty.required' => 'Enter a quantity.',
            'lines.*.qty.gt' => 'Enter a quantity above zero.',
        ]);
    }

    private function authorizeRead(): void
    {
        Gate::allowIf(Gate::any(['purchasing.rfq.manage', 'purchasing.orders.view']));
        $this->ensureEnabled();
    }

    private function authorizeManage(): void
    {
        Gate::authorize('purchasing.rfq.manage');
        $this->ensureEnabled();
    }

    private function ensureEnabled(): void
    {
        abort_unless($this->presenter->enabled(), 404);
    }

    private function ensureCompany(Rfq $rfq): void
    {
        abort_unless($rfq->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
