<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\DocumentService;
use App\Inventory\Enums\CountStatus;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Format;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\StockCount;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Approvals inbox: adjustments, scrap, opening balances, count adjustments and stock counts waiting for approval.
 * The creator's own documents never appear as approvable (separation of duties). Production documents (issue,
 * return, output) are posted by their production order and never pass through this inbox.
 */
class ApprovalController extends Controller
{
    use InventoryPages;

    /** @var list<DocumentType> */
    public const array TYPES = [DocumentType::Adjustment, DocumentType::Scrap, DocumentType::OpeningBalance, DocumentType::CountAdjustment];

    public function __construct(private readonly DocumentService $documents) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.items.view');

        $user = $this->actor($request);
        $tab = in_array($request->query('tab'), ['waiting', 'mine', 'history'], true) ? (string) $request->query('tab') : 'waiting';
        $costs = $this->canSeeCosts();
        $waitingDocs = self::waitingDocuments($user)->with(['creator:id,name', 'lines.item.valuation', 'lines.fromLocation', 'lines.toLocation', 'reasonCode'])->orderBy('submitted_at')->get();
        $waitingCounts = self::waitingCounts($user)->with('creator:id,name')->withCount('lines')->orderBy('submitted_at')->get();
        $mineDocs = $this->pending()->where('created_by', $user->id)->with(['creator:id,name', 'lines.item.valuation', 'lines.fromLocation', 'lines.toLocation', 'reasonCode'])->orderBy('submitted_at')->get();
        $mineCounts = StockCount::query()->where('company_id', Company::current()->id)->where('status', CountStatus::ForApproval)->where('created_by', $user->id)->with('creator:id,name')->withCount('lines')->get();

        $rows = match ($tab) {
            'waiting' => [...$this->documentRows($waitingDocs, $costs), ...$this->countRows($waitingCounts)],
            'mine' => [...$this->documentRows($mineDocs, $costs), ...$this->countRows($mineCounts)],
            default => $this->historyRows(),
        };

        $selectedId = $this->queryInt($request, 'document');
        $selected = $selectedId === null ? null : StockDocument::query()
            ->with(['creator:id,name', 'lines.item.valuation', 'lines.item.baseUom', 'lines.lot', 'lines.fromLocation', 'lines.toLocation', 'reasonCode', 'fromLocation', 'toLocation'])
            ->where('company_id', Company::current()->id)
            ->whereIn('doc_type', self::TYPES)
            ->find($selectedId);

        if ($selected === null && $tab !== 'history') {
            $first = $tab === 'waiting' ? $waitingDocs->first() : $mineDocs->first();
            $selected = $first?->load(['lines.item.baseUom', 'lines.lot', 'fromLocation', 'toLocation']);
        }

        return Inertia::render('inventory/approvals/index', [
            'tab' => $tab,
            'counts' => ['waiting' => $waitingDocs->count() + $waitingCounts->count(), 'mine' => $mineDocs->count() + $mineCounts->count()],
            'rows' => $rows,
            'selected' => $selected === null ? null : $this->detail($selected, $user, $costs),
            'ownWaiting' => [...$mineDocs->pluck('number')->all(), ...$mineCounts->pluck('number')->all()],
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    public function approve(Request $request, StockDocument $document): RedirectResponse
    {
        abort_unless($document->company_id === Company::current()->id && self::approvable($document), 404);
        Gate::authorize('approve', $document);

        $document = $this->documents->approve($document, $this->actor($request), (string) $request->input('idempotency_key', ''));
        Inertia::flash('message', "Approved and posted {$document->number}.");

        return to_route('inventory.approvals.index');
    }

    public function reject(Request $request, StockDocument $document): RedirectResponse
    {
        abort_unless($document->company_id === Company::current()->id && self::approvable($document), 404);
        Gate::authorize('approve', $document);

        $data = $request->validate(['comment' => ['required', 'string', 'max:1000']], ['comment.required' => 'Write a comment to reject the document.']);
        $document = $this->documents->reject($document, $this->actor($request), $data['comment']);
        Inertia::flash('message', "Rejected {$document->number}; it is back in draft.");

        return to_route('inventory.approvals.index');
    }

    /**
     * Documents the user may approve: waiting, an approvable type they hold the key for, not created by them.
     *
     * @return Builder<StockDocument>
     */
    public static function waitingDocuments(User $user): Builder
    {
        $types = array_values(array_filter(self::TYPES, fn (DocumentType $type): bool => $user->hasPermission($type->approvalPermission())));

        return StockDocument::query()
            ->where('company_id', Company::current()->id)
            ->where('status', DocumentStatus::ForApproval)
            ->whereIn('doc_type', $types === [] ? ['-'] : $types)
            ->where(fn (Builder $query) => $query->whereNull('created_by')->orWhere('created_by', '!=', $user->id));
    }

    /** The inbox handles only the approvable types; anything else (e.g. production documents) is not found here. */
    public static function approvable(StockDocument $document): bool
    {
        return in_array($document->doc_type, self::TYPES, true);
    }

    /** @return Builder<StockCount> */
    public static function waitingCounts(User $user): Builder
    {
        return StockCount::query()
            ->where('company_id', Company::current()->id)
            ->where('status', CountStatus::ForApproval)
            ->when(! $user->hasPermission('inventory.counts.approve'), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->where(fn (Builder $query) => $query->whereNull('created_by')->orWhere('created_by', '!=', $user->id))
            ->where(fn (Builder $query) => $query->whereNull('submitted_by')->orWhere('submitted_by', '!=', $user->id))
            ->whereDoesntHave('lines', fn (Builder $lines) => $lines->where('counted_by', $user->id));
    }

    /** Signed value of a document at current costs (gains/receipts positive, losses negative). */
    public static function documentValue(StockDocument $document): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach ($document->lines as $line) {
            $total = $total->plus(self::lineValue($line));
        }

        return $total;
    }

    private static function lineValue(StockDocumentLine $line): BigDecimal
    {
        $inbound = $line->toLocation?->holdsStock() === true && $line->fromLocation?->holdsStock() !== true;
        $outbound = $line->fromLocation?->holdsStock() === true && $line->toLocation?->holdsStock() !== true;
        $average = BigDecimal::of($line->item->valuation->average_cost ?? '0');

        if ($inbound) {
            return $line->unit_cost !== null ? BigDecimal::of($line->qty)->multipliedBy($line->unit_cost) : BigDecimal::of($line->qty_base)->multipliedBy($average);
        }

        return $outbound ? BigDecimal::of($line->qty_base)->multipliedBy($average)->negated() : BigDecimal::zero();
    }

    /** @return Builder<StockDocument> */
    private function pending(): Builder
    {
        return StockDocument::query()
            ->where('company_id', Company::current()->id)
            ->where('status', DocumentStatus::ForApproval)
            ->whereIn('doc_type', self::TYPES);
    }

    /**
     * @param  Collection<int, StockDocument>  $documents
     * @return list<array<string, mixed>>
     */
    private function documentRows(Collection $documents, bool $costs): array
    {
        return array_values($documents->map(fn (StockDocument $document): array => [
            'kind' => 'document',
            'id' => $document->id,
            'number' => $document->number,
            'type_label' => $document->doc_type->label(),
            'summary' => $this->summary($document),
            'created_by' => $this->userName($document->creator),
            'value' => $costs ? Format::money(self::documentValue($document)) : null,
            'waiting' => $this->waiting($document->submitted_at ?? $document->updated_at),
        ])->all());
    }

    /**
     * @param  Collection<int, StockCount>  $counts
     * @return list<array<string, mixed>>
     */
    private function countRows(Collection $counts): array
    {
        return array_values($counts->map(fn (StockCount $count): array => [
            'kind' => 'count',
            'id' => $count->id,
            'number' => $count->number,
            'type_label' => 'Count variance',
            'summary' => $count->name.' · '.$count->getAttribute('lines_count').' lines',
            'created_by' => $this->userName($count->creator),
            'value' => null,
            'waiting' => $this->waiting($count->submitted_at ?? $count->updated_at),
        ])->all());
    }

    /** @return list<array<string, mixed>> */
    private function historyRows(): array
    {
        return array_values(ActivityLog::query()
            ->with('user:id,name')
            ->where('company_id', Company::current()->id)
            ->whereIn('event', ['stock_document.approved', 'stock_document.rejected', 'stock_count.approved', 'stock_count.rejected'])
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (ActivityLog $entry): array => [
                'kind' => str_starts_with($entry->event, 'stock_count') ? 'count' : 'document',
                'id' => $entry->subject_id,
                'number' => $entry->description,
                'type_label' => str_ends_with($entry->event, 'approved') ? 'Approved' : 'Rejected',
                'summary' => is_string($entry->properties['comment'] ?? null) ? $entry->properties['comment'] : '',
                'created_by' => $this->userName($entry->user),
                'value' => null,
                'waiting' => $entry->created_at?->format('d M Y H:i') ?? '',
            ])->all());
    }

    private function summary(StockDocument $document): string
    {
        $lines = $document->lines;
        $reason = $document->reasonCode !== null ? ' · '.$document->reasonCode->code : '';

        if ($lines->count() === 1) {
            $line = $lines->first();

            return Format::raw($line->qty_base).' '.($line->item->name ?? '').$reason;
        }

        return $lines->count().' lines'.$reason;
    }

    /** @return array<string, mixed> */
    private function detail(StockDocument $document, User $user, bool $costs): array
    {
        $isApprover = $user->hasPermission($document->doc_type->approvalPermission());
        $own = $document->created_by === $user->id;
        $waiting = $document->status === DocumentStatus::ForApproval;

        return [
            'id' => $document->id,
            'number' => $document->number,
            'type_label' => $document->doc_type->label(),
            'status' => $document->status->value,
            'created_by' => $this->userName($document->creator),
            'created_at' => $document->created_at?->format('d M Y H:i'),
            'reason' => $document->reasonCode !== null ? "{$document->reasonCode->code} · {$document->reasonCode->name}" : null,
            'route' => $this->locationLabel($document->fromLocation).' → '.$this->locationLabel($document->toLocation),
            'notes' => $document->notes,
            'value' => $costs ? Format::money(self::documentValue($document)) : null,
            'lines' => $document->lines->map(function (StockDocumentLine $line) use ($costs): array {
                $value = self::lineValue($line);
                $outbound = $value->isNegative() || ($line->fromLocation?->holdsStock() === true && $line->toLocation?->holdsStock() !== true);

                return [
                    'item' => trim(($line->item->sku ?? '').' '.($line->item->name ?? '')),
                    'lot' => $line->lot->lot_no ?? $line->lot_no,
                    'location' => $this->locationLabel($outbound ? $line->fromLocation : $line->toLocation),
                    'qty' => ($outbound ? '−' : '+').Format::qty($line->qty_base, $line->item->baseUom->rounding_precision ?? 4).' '.($line->item->baseUom->symbol ?? ''),
                    'value' => $costs ? Format::money($value) : null,
                ];
            })->values()->all(),
            'can_approve' => $waiting && $isApprover && ! $own,
            'is_own' => $own,
        ];
    }

    private function waiting(?CarbonInterface $since): string
    {
        if ($since === null) {
            return '';
        }

        $minutes = (int) $since->diffInMinutes(now());

        return match (true) {
            $minutes < 60 => max(1, $minutes).' min',
            $minutes < 1440 => intdiv($minutes, 60).' h',
            default => intdiv($minutes, 1440).' d',
        };
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
