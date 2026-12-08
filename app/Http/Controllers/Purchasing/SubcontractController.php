<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Inventory\Enums\Feature;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Models\User;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\SubcontractPresenter;
use App\Purchasing\SubcontractService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Subcontract operations on a purchase order line (send / return components, write off at the subcontractor,
 * receive finished goods) and the "At subcontractors" page. Every route refuses (404) with the toggle off.
 */
class SubcontractController extends Controller
{
    public function __construct(
        private readonly SubcontractService $subcontracts,
        private readonly SubcontractPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureEnabled();
        $location = filter_var($request->query('location'), FILTER_VALIDATE_INT);

        return Inertia::render('purchasing/subcontractors/index', $this->presenter->stock($location === false ? null : $location));
    }

    public function sendComponents(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $this->authorizeMove($order);
        $data = $this->componentInput($request);
        $document = $this->subcontracts->sendComponents($order, $data['line'], $this->actor($request), $data['lines'], $data['date'], $data['key']);

        return $this->done($order, "Components sent to the subcontractor ({$document->number}).");
    }

    public function returnComponents(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $this->authorizeMove($order);
        $data = $this->componentInput($request);
        $document = $this->subcontracts->returnComponents($order, $data['line'], $this->actor($request), $data['lines'], $data['date'], $data['key']);

        return $this->done($order, "Components returned from the subcontractor ({$document->number}).");
    }

    public function writeOff(Request $request, PurchaseOrder $order): RedirectResponse
    {
        // A write-off creates and posts a scrap document: the same keys as sending, plus approve under adjustment approval.
        Gate::authorize('inventory.documents.create');
        Gate::authorize('inventory.documents.post');

        if (InventorySetting::current()->enabled(Feature::AdjustmentApproval)) {
            Gate::authorize('inventory.adjustments.approve');
        }

        $this->ensureScope($order);
        $reason = $request->validate(['reason_code_id' => ['required', 'integer']], ['reason_code_id.required' => 'Choose a reason code.']);
        $data = $this->componentInput($request);
        $document = $this->subcontracts->writeOff($order, $data['line'], $this->actor($request), $data['lines'], (int) $reason['reason_code_id'], $data['date'], $data['key']);

        return $this->done($order, "Components written off at the subcontractor ({$document->number}).");
    }

    public function receive(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        Gate::authorize('inventory.documents.post');
        $this->ensureScope($order);

        $validated = $request->validate([
            'purchase_order_line_id' => ['required', 'integer'],
            'good_qty' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'scrap_qty' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lot_no' => ['nullable', 'string', 'max:64'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'output_location_id' => ['nullable', 'integer'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'idempotency_key' => ['required', 'uuid'],
            'materials' => ['nullable', 'array', 'max:200'],
            'materials.*.item_id' => ['required', 'integer'],
            'materials.*.qty' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ], [
            'idempotency_key.uuid' => 'This form is out of date. Reload the page and try again.',
            'good_qty.required' => 'Enter the good qty received (0 when only scrap is reported).',
            'date.before_or_equal' => 'The receipt date cannot be in the future.',
            'materials.*.qty.required' => 'Enter the qty used, or 0.',
        ]);

        /** @var list<array{item_id: int|string, qty: int|float|string}>|null $materials */
        $materials = $validated['materials'] ?? null;

        $document = $this->subcontracts->receive($order, (int) $validated['purchase_order_line_id'], $this->actor($request), [
            'good_qty' => (string) $validated['good_qty'],
            'scrap_qty' => isset($validated['scrap_qty']) ? (string) $validated['scrap_qty'] : '0',
            'lot_no' => $this->text($validated['lot_no'] ?? null),
            'expiry_date' => $this->text($validated['expiry_date'] ?? null),
            'output_location_id' => isset($validated['output_location_id']) ? (int) $validated['output_location_id'] : null,
            'materials' => $materials === null ? null : array_map(fn (array $row): array => ['item_id' => (int) $row['item_id'], 'qty' => (string) $row['qty']], $materials),
            'date' => (string) $validated['date'],
        ], (string) $validated['idempotency_key']);

        return $this->done($order, "Finished goods received ({$document->number}); {$order->number} is updated.");
    }

    private function authorizeMove(PurchaseOrder $order): void
    {
        Gate::authorize('inventory.documents.create');
        Gate::authorize('inventory.documents.post');
        $this->ensureScope($order);
    }

    /** @return array{line: int, lines: list<array{item_id: int, qty: string, uom_id: int, lot_no: string|null}>, date: string, key: string} */
    private function componentInput(Request $request): array
    {
        $validated = $request->validate([
            'purchase_order_line_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'idempotency_key' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'lines.*.uom_id' => ['required', 'integer'],
            'lines.*.lot_no' => ['nullable', 'string', 'max:64'],
        ], [
            'lines.required' => 'Add at least one component.',
            'idempotency_key.uuid' => 'This form is out of date. Reload the page and try again.',
            'date.before_or_equal' => 'The date cannot be in the future.',
        ]);

        /** @var array<int, array<string, mixed>> $rows */
        $rows = $validated['lines'];
        $lines = [];

        foreach ($rows as $row) {
            $qty = trim((string) ($row['qty'] ?? ''));

            if ($qty === '' || (float) $qty === 0.0) {
                continue;
            }

            $lines[] = ['item_id' => (int) $row['item_id'], 'qty' => $qty, 'uom_id' => (int) $row['uom_id'], 'lot_no' => $this->text($row['lot_no'] ?? null)];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Enter a qty on at least one component.']);
        }

        return [
            'line' => (int) $validated['purchase_order_line_id'],
            'lines' => $lines,
            'date' => (string) $validated['date'],
            'key' => (string) $validated['idempotency_key'],
        ];
    }

    private function done(PurchaseOrder $order, string $message): RedirectResponse
    {
        Inertia::flash('message', $message);

        return to_route('purchasing.orders.show', $order);
    }

    private function ensureScope(PurchaseOrder $order): void
    {
        $this->ensureEnabled();
        abort_unless($order->company_id === Company::current()->id, 404);
    }

    private function ensureEnabled(): void
    {
        abort_unless(PurchasingSetting::current()->enabled(PurchasingFeature::Subcontracting), 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
