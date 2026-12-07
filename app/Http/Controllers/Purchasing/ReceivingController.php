<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\ReceiptApproval;
use App\Models\StockDocument;
use App\Models\User;
use App\Purchasing\ReceiptApprovalService;
use App\Purchasing\ReceivingPresenter;
use App\Purchasing\ReceivingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Receiving against a purchase order: the receive-goods screen (Inventory goods receipt), delivery
 * confirmation of non-stock / asset lines, service acceptance, and closing the order.
 */
class ReceivingController extends Controller
{
    public function __construct(
        private readonly ReceivingService $receiving,
        private readonly ReceivingPresenter $presenter,
    ) {}

    public function create(PurchaseOrder $order): Response|RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($order);

        $refusal = $this->presenter->receiveRefusal($order);

        if ($refusal !== null) {
            Inertia::flash('message', $refusal);

            return to_route('purchasing.orders.show', $order);
        }

        return Inertia::render('purchasing/orders/receive', $this->presenter->receive($order));
    }

    public function store(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($order);
        $post = $request->boolean('post');

        if ($post) {
            Gate::authorize('inventory.documents.post');
        }

        $validated = $request->validate([
            'posting_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => [$post ? 'required' : 'nullable', 'string', 'max:100'],
            'lines' => ['required', 'array', 'max:200'],
            'lines.*.purchase_order_line_id' => ['required', 'integer'],
            'lines.*.qty' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'lines.*.uom_id' => ['required_with:lines.*.qty', 'nullable', 'integer'],
            'lines.*.to_location_id' => ['required_with:lines.*.qty', 'nullable', 'integer'],
            'lines.*.lot_no' => ['nullable', 'string', 'max:64'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.serial_no' => ['nullable', 'string', 'max:64'],
        ], [
            'posting_date.required' => 'Enter the receipt date.',
            'lines.*.qty.gt' => 'Enter a qty above zero, or leave it blank to skip the line.',
            'lines.*.uom_id.required_with' => 'Select a unit.',
            'lines.*.to_location_id.required_with' => 'Choose where the goods go.',
        ]);

        $lines = [];

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $validated['lines'];

        foreach ($rows as $row => $line) {
            if (! isset($line['qty']) || trim((string) $line['qty']) === '') {
                continue;
            }

            $lines[] = [
                'row' => (int) $row,
                'purchase_order_line_id' => (int) $line['purchase_order_line_id'],
                'qty' => trim((string) $line['qty']),
                'uom_id' => (int) $line['uom_id'],
                'to_location_id' => (int) $line['to_location_id'],
                'lot_no' => $this->stringOrNull($line['lot_no'] ?? null),
                'expiry_date' => $this->stringOrNull($line['expiry_date'] ?? null),
                'serial_no' => $this->stringOrNull($line['serial_no'] ?? null),
            ];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Enter a received qty on at least one line.']);
        }

        $document = $this->receiving->receiveGoods($order, $this->actor($request), [
            'posting_date' => (string) $validated['posting_date'],
            'notes' => $this->stringOrNull($validated['notes'] ?? null),
            'lines' => $lines,
        ], $post ? (string) $validated['idempotency_key'] : null);

        if (ReceiptApproval::query()->where('stock_document_id', $document->id)->exists()) {
            Inertia::flash('message', 'Over-receipt sent for approval.');

            return to_route($post ? 'purchasing.orders.show' : 'inventory.documents.show', $post ? $order : $document);
        }

        if ($post) {
            Inertia::flash('message', "Goods receipt {$document->number} posted; {$order->number} is updated.");

            return to_route('purchasing.orders.show', $order);
        }

        Inertia::flash('message', "Goods receipt {$document->number} saved as a draft. Check it and post it to update {$order->number}.");

        return to_route('inventory.documents.show', $document);
    }

    /** Ask for over-receipt approval of an existing goods receipt draft that went over the tolerance after it was created. */
    public function requestApproval(Request $request, PurchaseOrder $order, StockDocument $document, ReceiptApprovalService $approvals): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($order);
        abort_unless($document->company_id === $order->company_id, 404);

        $approvals->requestForDraft($document, $order, $this->actor($request));

        Inertia::flash('message', 'Over-receipt sent for approval.');

        return to_route('purchasing.orders.show', $order);
    }

    public function confirmDelivery(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($order);

        $validated = $request->validate([
            'purchase_order_line_id' => ['required', 'integer'],
            'qty' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'received_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'qty.required' => 'Enter the delivered qty.',
            'qty.gt' => 'Enter a qty above zero.',
            'received_at.before_or_equal' => 'The delivery date cannot be in the future.',
        ]);

        $this->receiving->confirmDelivery(
            $order,
            (int) $validated['purchase_order_line_id'],
            $this->actor($request),
            (string) $validated['qty'],
            (string) $validated['received_at'],
            $this->stringOrNull($validated['note'] ?? null),
        );

        Inertia::flash('message', 'Delivery confirmed.');

        return to_route('purchasing.orders.show', $order);
    }

    public function acceptService(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureCompany($order);

        $validated = $request->validate([
            'purchase_order_line_id' => ['required', 'integer'],
            'pct' => ['required', 'numeric', 'gt:0', 'max:100'],
            'accepted_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'pct.required' => 'Enter how much of the service is done, in %.',
            'pct.max' => 'A service cannot be accepted beyond 100%.',
            'accepted_at.before_or_equal' => 'The acceptance date cannot be in the future.',
        ]);

        $this->receiving->acceptService(
            $order,
            (int) $validated['purchase_order_line_id'],
            $this->actor($request),
            (string) $validated['pct'],
            (string) $validated['accepted_at'],
            $this->stringOrNull($validated['note'] ?? null),
        );

        Inertia::flash('message', 'Service acceptance recorded.');

        return to_route('purchasing.orders.show', $order);
    }

    public function close(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('purchasing.orders.create');
        $this->ensureCompany($order);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'reason.required' => 'Give a reason for closing.',
            'reason.max' => 'Keep the reason under 500 characters.',
        ]);

        $this->receiving->close($order, $this->actor($request), (string) $validated['reason']);

        Inertia::flash('message', "Purchase order {$order->number} closed.");

        return to_route('purchasing.orders.show', $order);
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

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
