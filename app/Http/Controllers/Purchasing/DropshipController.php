<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DropshipConfirmation;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Purchasing\DropshipPresenter;
use App\Purchasing\DropshipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Drop-ship deliveries: Confirm delivery on a drop-ship order (same keys as Receive goods with posting:
 * inventory.documents.create + inventory.documents.post), the proof-of-delivery photo, and the "not yet billed"
 * list with Mark billed (accounting.journals.post). Every action checks its permission, then that the dropship
 * feature is on (404 when off), like the other optional purchasing features.
 */
class DropshipController extends Controller
{
    private const int PAGE_SIZE = 25;

    public function __construct(
        private readonly DropshipService $dropship,
        private readonly DropshipPresenter $presenter,
    ) {}

    public function create(PurchaseOrder $order): Response|RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $this->ensureEnabled();
        $this->ensureCompany($order->company_id);

        $refusal = $this->dropship->refusal($order);

        if ($refusal !== null) {
            Inertia::flash('message', $refusal);

            return to_route('purchasing.orders.show', $order);
        }

        return Inertia::render('purchasing/orders/confirm-dropship', $this->presenter->confirm($order));
    }

    public function store(Request $request, PurchaseOrder $order): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        Gate::authorize('inventory.documents.post');
        $this->ensureEnabled();
        $this->ensureCompany($order->company_id);

        $validated = $request->validate([
            'delivered_on' => ['required', 'date_format:Y-m-d'],
            'received_by_name' => ['required', 'string', 'max:150'],
            'supplier_dr_no' => ['required', 'string', 'max:100'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'idempotency_key' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'max:200'],
            'lines.*.purchase_order_line_id' => ['required', 'integer'],
            'lines.*.qty' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'lines.*.lot_no' => ['nullable', 'string', 'max:64'],
        ], [
            'idempotency_key.uuid' => 'This form is out of date. Reload the page and try again.',
            'delivered_on.required' => 'Enter the delivery date.',
            'received_by_name.required' => 'Enter who received the goods at the customer.',
            'supplier_dr_no.required' => "Enter the supplier's delivery receipt (DR) number.",
            'photo.image' => 'The proof of delivery must be a photo (JPG, PNG or WebP).',
            'photo.mimes' => 'The proof of delivery must be a photo (JPG, PNG or WebP).',
            'photo.max' => 'The photo must be 5 MB or smaller.',
            'lines.*.qty.gt' => 'Enter a qty above zero, or leave it blank to skip the line.',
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
                'lot_no' => $this->stringOrNull($line['lot_no'] ?? null),
            ];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Enter a delivered qty on at least one line.']);
        }

        $photo = $request->file('photo');
        $confirmation = $this->dropship->confirm($order, $this->actor($request), [
            'delivered_on' => (string) $validated['delivered_on'],
            'received_by_name' => trim((string) $validated['received_by_name']),
            'supplier_dr_no' => trim((string) $validated['supplier_dr_no']),
            'lines' => $lines,
        ], $photo instanceof UploadedFile ? $photo : null, (string) $validated['idempotency_key']);

        $number = $confirmation->document()->value('number');
        Inertia::flash('message', "Delivery to the customer confirmed with {$number}; {$order->number} is updated.");

        return to_route('purchasing.orders.show', $order);
    }

    /** The proof-of-delivery photo, shown inline; behind the purchase order view permission. */
    public function photo(DropshipConfirmation $dropshipConfirmation): StreamedResponse
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureEnabled();
        $this->ensureCompany($dropshipConfirmation->company_id);

        $path = $dropshipConfirmation->attachment_path;
        $disk = Storage::disk(DropshipService::DISK);
        abort_if($path === null || ! $disk->exists($path), 404);

        return $disk->response($path, 'proof-of-delivery-'.$dropshipConfirmation->id.'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, max-age=0, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function index(Request $request): Response
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureEnabled();

        $billed = $request->query('status') === 'billed';
        $prices = $this->presenter->showPrices();
        $companyId = Company::current()->id;
        $page = $this->presenter->listQuery($companyId, $billed)
            ->orderBy($billed ? 'billed_at' : 'delivered_on', $billed ? 'desc' : 'asc')
            ->orderBy('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();
        $user = $request->user();
        $rows = [];

        // Rows are built for the whole page at once (one query for the DS lines), then mapped back.
        foreach ($this->presenter->rows($page->getCollection(), $prices, $user instanceof User ? $user->id : null) as $row) {
            $rows[$row['id']] = $row;
        }

        return Inertia::render('purchasing/dropship/index', [
            'status' => $billed ? 'billed' : 'open',
            'counts' => [
                'open' => $this->presenter->listQuery($companyId, false)->count(),
                'billed' => $this->presenter->listQuery($companyId, true)->count(),
            ],
            'deliveries' => $page->through(fn (DropshipConfirmation $confirmation): array => $rows[$confirmation->id]),
            'can' => [
                'view_prices' => $prices,
                'mark_billed' => Gate::allows('accounting.journals.post'),
            ],
        ]);
    }

    /** CSV of the open (not yet billed) list; amounts only with the price permission. */
    public function export(): StreamedResponse
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureEnabled();

        $prices = $this->presenter->showPrices();
        $query = $this->presenter->listQuery(Company::current()->id, false)->orderBy('delivered_on')->orderBy('id');

        return response()->streamDownload(function () use ($query, $prices): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['Delivered', 'PO', 'Customer', 'Customer ref', 'Supplier DR', 'Received by', 'DS document', 'Items', ...($prices ? ['Clearing (PHP)'] : [])], escape: '');

            // Chunks keep the delivered_on order (lazyById would page by id); rows are built per chunk.
            $query->chunk(200, function ($confirmations) use ($out, $prices): void {
                foreach ($this->presenter->rows($confirmations, $prices, null) as $row) {
                    $this->exportRow($out, $row, $prices);
                }
            });

            fclose($out);
        }, 'dropship-not-yet-billed-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $row
     */
    private function exportRow($out, array $row, bool $prices): void
    {
        /** @var list<array{item: string, qty: string, unit: string, lot_no: string|null}> $lines */
        $lines = $row['items'];
        $items = implode('; ', array_map(fn (array $item): string => "{$item['item']} × {$item['qty']} {$item['unit']}".($item['lot_no'] ? " (lot {$item['lot_no']})" : ''), $lines));

        fputcsv($out, array_map($this->neutraliseFormula(...), [
            $row['delivered_on'],
            $row['order']['number'] ?? '',
            $row['customer'] ?? '',
            $row['customer_ref'] ?? '',
            $row['supplier_dr_no'],
            $row['received_by_name'],
            $row['document']['number'] ?? '',
            $items,
            ...($prices ? [str_replace(',', '', (string) $row['clearing'])] : []),
        ]), escape: '');
    }

    public function markBilled(Request $request, DropshipConfirmation $dropshipConfirmation): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $this->ensureEnabled();
        $this->ensureCompany($dropshipConfirmation->company_id);

        $validated = $request->validate([
            'billed_reference' => ['required', 'string', 'max:100'],
        ], [
            'billed_reference.required' => 'Enter the customer invoice or billing reference.',
        ]);

        $confirmation = $this->dropship->markBilled($dropshipConfirmation, $this->actor($request), (string) $validated['billed_reference']);
        $number = $confirmation->document->number ?? 'The delivery';
        Inertia::flash('message', "{$number} marked billed. Book Dr COGS / Cr drop-ship clearing for it by journal.");

        return back();
    }

    private function ensureEnabled(): void
    {
        abort_unless($this->dropship->enabled(), 404);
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

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** Spreadsheet formula injection guard: a leading =, +, - or @ is prefixed with an apostrophe. */
    private function neutraliseFormula(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
