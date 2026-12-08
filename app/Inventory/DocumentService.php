<?php

namespace App\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\OpeningBalanceStatus;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\Posting\LineRules;
use App\Manufacturing\Enums\ProductionOrderType;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OpeningBalanceImport;
use App\Models\ProductionOrder;
use App\Models\ReasonCode;
use App\Models\StockCount;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\Uom;
use App\Models\User;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Document lifecycle: draft → (for approval) → posted | in transit → posted; draft/for approval → cancelled.
 *
 * Line `id` (update only) names an existing line of the same document; `purchase_order_line_id` links a line to a
 * Purchasing PO line (see PurchaseOrderLink). Callers inside the application (Purchasing) may pass the link; the
 * HTTP request never does, so an Inventory-UI edit carries the link over from the line with the same id.
 *
 * Drop-ship documents (Purchasing only): header `direction` 'delivery' (default: Supplier → Customer) or 'return'
 * (Customer → Supplier); every line moves between those two virtual locations and needs a unit cost.
 *
 * Subcontractor locations are refused on every document except those the subcontract flows create (source = a
 * subcontract production order, its consume location only: transfer, scrap, production issue) and count adjustments
 * of a stock count. Clerks therefore can never pick them.
 *
 * @phpstan-type LineInput array{id?: int|null, item_id: int, qty: string, uom_id: int, direction?: string|null, from_location_id?: int|null, to_location_id?: int|null, lot_id?: int|null, lot_no?: string|null, expiry_date?: string|null, serial_no?: string|null, unit_cost?: string|null, notes?: string|null, purchase_order_line_id?: int|null}
 * @phpstan-type DocumentInput array{doc_type?: string, direction?: string|null, posting_date: string, reference?: string|null, partner_name?: string|null, reason_code_id?: int|null, from_location_id?: int|null, to_location_id?: int|null, notes?: string|null, lines: list<LineInput>}
 */
class DocumentService
{
    public function __construct(
        private readonly UomConverter $converter,
        private readonly DocumentNumberer $numberer,
        private readonly PostingService $posting,
        private readonly LineRules $lineRules,
        private readonly PurchaseOrderLink $purchaseOrderLink,
    ) {}

    /**
     * Create a draft. Purchasing creates vendor returns here (DocumentType::VendorReturn, source = its model) and
     * then posts them with PostingService::post.
     *
     * @param  DocumentInput  $data
     */
    public function createDraft(User $user, DocumentType $type, array $data, ?Model $source = null): StockDocument
    {
        return DB::transaction(function () use ($user, $type, $data, $source): StockDocument {
            $company = Company::current();
            $document = new StockDocument(['doc_type' => $type]);
            $document->company_id = $company->id;
            $document->status = DocumentStatus::Draft;
            $document->created_by = $user->id;

            if ($source !== null) {
                $document->source()->associate($source);
            }

            $this->fillHeader($document, $data);
            $document->number = $this->numberer->next($type, $company->id, $document->posting_date->year);
            $document->save();
            $this->replaceLines($document, $data['lines']);

            ActivityLogger::record('stock_document.created', $document, "Created {$type->label()} {$document->number}.");

            return $document->refresh();
        }, attempts: 3);
    }

    /**
     * @param  DocumentInput  $data
     */
    public function updateDraft(StockDocument $document, User $user, array $data): StockDocument
    {
        return DB::transaction(function () use ($document, $user, $data): StockDocument {
            $document = StockDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if (! $document->isDraft()) {
                throw new DocumentStateException("{$document->number} is {$document->status->label()} and can no longer be edited.");
            }

            $this->fillHeader($document, $data);
            $document->updated_by = $user->id;
            $document->save();
            $this->replaceLines($document, $data['lines']);

            ActivityLogger::record('stock_document.updated', $document, "Updated draft {$document->number}.");

            return $document->refresh();
        }, attempts: 3);
    }

    public function submit(StockDocument $document, User $user): StockDocument
    {
        return DB::transaction(function () use ($document, $user): StockDocument {
            $document = StockDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if (! $document->isDraft()) {
                throw new DocumentStateException("{$document->number} is {$document->status->label()} and cannot be submitted.");
            }

            if (! $document->doc_type->needsApproval(InventorySetting::current())) {
                throw new DocumentStateException("{$document->doc_type->label()} documents do not need approval. Post it instead.");
            }

            foreach ($this->lineRules->problems($document) as $field => $message) {
                throw new StockRuleException($message, $field);
            }

            $document->status = DocumentStatus::ForApproval;
            $document->submitted_by = $user->id;
            $document->submitted_at = now();
            $document->save();

            ActivityLogger::record('stock_document.submitted', $document, "Submitted {$document->number} for approval.");

            return $document;
        }, attempts: 3);
    }

    /**
     * Approve and post. The approver needs the type's approval key and must not be the creator.
     *
     * @throws AuthorizationException
     */
    public function approve(StockDocument $document, User $user, string $idempotencyKey): StockDocument
    {
        $this->assertCanApprove($document, $user);

        return $this->posting->approve($document, $user, $idempotencyKey);
    }

    /** @throws AuthorizationException */
    public function assertCanApprove(StockDocument $document, User $user): void
    {
        if (! $user->hasPermission($document->doc_type->approvalPermission())) {
            throw new AuthorizationException('You do not have permission to approve this document.');
        }

        if ($document->created_by === $user->id) {
            throw new AuthorizationException('The person who created this document cannot approve it.');
        }

        if ($document->wasPreparedBy($user)) {
            throw new AuthorizationException('You edited or submitted this document, so someone else must approve it.');
        }
    }

    /**
     * Send a document waiting for approval back to draft. The comment is required and logged.
     *
     * @throws AuthorizationException
     */
    public function reject(StockDocument $document, User $user, string $comment): StockDocument
    {
        $this->assertCanApprove($document, $user);

        if (trim($comment) === '') {
            throw new DocumentStateException('Write a comment to reject the document.', 'comment');
        }

        return DB::transaction(function () use ($document, $comment): StockDocument {
            $document = StockDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if ($document->status !== DocumentStatus::ForApproval) {
                throw new DocumentStateException("{$document->number} is {$document->status->label()} and cannot be rejected.");
            }

            $document->status = DocumentStatus::Draft;
            $document->submitted_by = null;
            $document->submitted_at = null;
            $document->save();

            ActivityLogger::record('stock_document.rejected', $document, "Rejected {$document->number}: {$comment}", ['comment' => trim($comment)]);

            return $document;
        }, attempts: 3);
    }

    public function cancel(StockDocument $document, User $user): StockDocument
    {
        return DB::transaction(function () use ($document, $user): StockDocument {
            $document = StockDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if (! in_array($document->status, [DocumentStatus::Draft, DocumentStatus::ForApproval], true)) {
                throw new DocumentStateException("{$document->number} is {$document->status->label()} and cannot be cancelled. Reverse it instead.");
            }

            $document->status = DocumentStatus::Cancelled;
            $document->cancelled_by = $user->id;
            $document->cancelled_at = now();
            $document->save();

            ActivityLogger::record('stock_document.cancelled', $document, "Cancelled {$document->number}.");

            return $document;
        }, attempts: 3);
    }

    /**
     * Turn a checked opening-balance import into ONE opening_balance document waiting for approval
     * (Adjustment virtual → location, counter-account from the import).
     */
    public function createOpeningBalance(OpeningBalanceImport $import, User $user): StockDocument
    {
        return DB::transaction(function () use ($import, $user): StockDocument {
            $import = OpeningBalanceImport::query()->whereKey($import->id)->lockForUpdate()->firstOrFail();

            if ($import->status === OpeningBalanceStatus::Posted || $import->document_id !== null) {
                throw new DocumentStateException('This import is already posted.', 'import');
            }

            $lines = [];

            foreach ($import->rows()->get() as $row) {
                foreach ($row->issues ?? [] as $issue) {
                    if ($issue['level'] === 'error') {
                        throw new StockRuleException("Row {$row->row_no} has errors. Fix the file and upload it again.", 'import');
                    }
                }

                $item = $row->item_id === null ? null : Item::query()->find($row->item_id);

                if ($item === null || $row->location_id === null || $row->qty === null) {
                    throw new StockRuleException("Row {$row->row_no} is incomplete.", 'import');
                }

                $uomId = $row->uom === null || trim($row->uom) === ''
                    ? $item->base_uom_id
                    : (Uom::query()->where('company_id', $import->company_id)->where('symbol', trim($row->uom))->value('id') ?? $item->base_uom_id);

                $lines[] = [
                    'item_id' => $item->id,
                    'qty' => $row->qty,
                    'uom_id' => (int) $uomId,
                    'to_location_id' => $row->location_id,
                    'lot_no' => $row->lot_no,
                    'expiry_date' => $row->expiry_date,
                    'unit_cost' => $row->unit_cost,
                ];
            }

            $document = $this->createDraft($user, DocumentType::OpeningBalance, [
                'posting_date' => $import->balance_date->toDateString(),
                'reference' => $import->file_name,
                'reason_code_id' => ReasonCode::query()->where('company_id', $import->company_id)->where('code', 'OPN')->value('id'),
                'notes' => "Opening balance import #{$import->id}.",
                'lines' => $lines,
            ], $import);
            $document = $this->submit($document, $user);

            $import->status = OpeningBalanceStatus::Posted;
            $import->document_id = $document->id;
            $import->save();

            return $document;
        }, attempts: 3);
    }

    public function receive(StockDocument $document, User $user, string $idempotencyKey): StockDocument
    {
        return $this->posting->receive($document, $user, $idempotencyKey);
    }

    /**
     * @param  DocumentInput  $data
     */
    private function fillHeader(StockDocument $document, array $data): void
    {
        $type = $document->doc_type;
        $document->posting_date = CarbonImmutable::parse($data['posting_date'])->startOfDay();
        $document->reference = $this->text($data['reference'] ?? null);
        $document->partner_name = $this->text($data['partner_name'] ?? null);
        $document->reason_code_id = $data['reason_code_id'] ?? null;
        $document->notes = $this->text($data['notes'] ?? null);

        if ($type === DocumentType::Dropship) {
            [$fromType, $toType] = $this->dropshipEnds($data['direction'] ?? null);
            $document->from_location_id = Location::system($fromType)->id;
            $document->to_location_id = Location::system($toType)->id;

            return;
        }

        $document->from_location_id = $type->sourceType() !== null
            ? Location::system($type->sourceType())->id
            : ($data['from_location_id'] ?? null);
        $document->to_location_id = $type->destinationType() !== null
            ? Location::system($type->destinationType())->id
            : ($data['to_location_id'] ?? null);

        foreach (['from_location_id', 'to_location_id'] as $field) {
            $id = $document->getAttribute($field);

            if (is_int($id) && ! $this->isSystemLocation($id)) {
                $this->internalLocation($id, $field, $document);
            }
        }
    }

    /**
     * Drop-ship direction: delivery = Supplier → Customer (default), return = Customer → Supplier.
     *
     * @return array{0: LocationType, 1: LocationType}
     */
    private function dropshipEnds(mixed $direction): array
    {
        $direction = $direction === null || $direction === '' ? 'delivery' : $direction;

        return match ($direction) {
            'delivery' => [LocationType::Supplier, LocationType::Customer],
            'return' => [LocationType::Customer, LocationType::Supplier],
            default => throw new StockRuleException('Choose whether the drop-ship document is a delivery or a return.', 'direction'),
        };
    }

    /**
     * @param  list<LineInput>  $lines
     */
    private function replaceLines(StockDocument $document, array $lines): void
    {
        if ($lines === []) {
            throw new StockRuleException('Add at least one line.', 'lines');
        }

        $linked = $this->purchaseOrderLink->enabled();
        // PO links of the lines being replaced, keyed by line id: only lines of THIS document can pass theirs on.
        $existingLinks = $linked
            ? StockDocumentLine::query()->where('document_id', $document->id)->pluck(PurchaseOrderLink::COLUMN, 'id')->all()
            : [];

        StockDocumentLine::query()->where('document_id', $document->id)->delete();
        $type = $document->doc_type;

        foreach ($lines as $index => $input) {
            $field = "lines.{$index}";
            $item = Item::query()->with('baseUom')->where('company_id', $document->company_id)->find($input['item_id']);

            if ($item === null || $item->status !== RecordStatus::Active) {
                throw new StockRuleException('Select an active item.', "{$field}.item_id");
            }

            $uom = Uom::query()->where('company_id', $document->company_id)->find($input['uom_id'])
                ?? throw new StockRuleException('Select a unit of measure.', "{$field}.uom_id");

            try {
                $qtyBase = $this->converter->toBase($item, $uom, $input['qty']);
            } catch (UomConversionException $exception) {
                throw $exception->forField("{$field}.{$exception->field()}");
            }

            [$from, $to] = $this->lineLocations($document, $type, $input, $field);
            $lot = $this->lineLot($item, $input['lot_id'] ?? null, "{$field}.lot_id");

            $line = new StockDocumentLine([
                'line_no' => $index + 1,
                'item_id' => $item->id,
                'qty' => $input['qty'],
                'uom_id' => $uom->id,
                'qty_base' => $qtyBase,
                'from_location_id' => $from,
                'to_location_id' => $to,
                'lot_id' => $lot?->id,
                'lot_no' => $lot->lot_no ?? $this->text($input['lot_no'] ?? null),
                'expiry_date' => $lot?->expiry_date?->toDateString() ?? $this->text($input['expiry_date'] ?? null),
                'serial_no' => $this->text($input['serial_no'] ?? null),
                'unit_cost' => $type->recordsLineCost() ? $this->text($input['unit_cost'] ?? null) : null,
                'notes' => $this->text($input['notes'] ?? null),
            ]);
            $line->document_id = $document->id;

            if ($linked) {
                $line->setAttribute(PurchaseOrderLink::COLUMN, array_key_exists(PurchaseOrderLink::COLUMN, $input)
                    ? $this->purchaseOrderLink->value($input[PurchaseOrderLink::COLUMN])
                    : $this->purchaseOrderLink->value($existingLinks[$input['id'] ?? 0] ?? null));
            }

            $line->save();
        }
    }

    /**
     * Resolve where a line moves from and to. Outside parties are virtual locations; adjustments use
     * `direction` (gain: Adjustment → location, loss: location → Adjustment).
     *
     * @param  LineInput  $input
     * @return array{0: int, 1: int}
     */
    private function lineLocations(StockDocument $document, DocumentType $type, array $input, string $field): array
    {
        $from = $input['from_location_id'] ?? null;
        $to = $input['to_location_id'] ?? null;

        if ($type === DocumentType::Dropship) {
            // Both ends come from the header direction (virtual Supplier / Customer locations).
            return [(int) $document->from_location_id, (int) $document->to_location_id];
        }

        if ($type->isAdjustment()) {
            $direction = $input['direction'] ?? null;

            if (! in_array($direction, ['gain', 'loss'], true)) {
                throw new StockRuleException('Choose whether the line is a gain or a loss.', "{$field}.direction");
            }

            $adjustment = Location::system(LocationType::Adjustment)->id;
            $location = $direction === 'gain'
                ? ($to ?? $from ?? $document->to_location_id ?? $document->from_location_id)
                : ($from ?? $to ?? $document->from_location_id ?? $document->to_location_id);
            $location = $this->internalLocation($location, "{$field}.".($direction === 'gain' ? 'to_location_id' : 'from_location_id'), $document);

            return $direction === 'gain' ? [$adjustment, $location] : [$location, $adjustment];
        }

        $from = $type->sourceType() !== null
            ? Location::system($type->sourceType())->id
            : $this->internalLocation($from ?? $document->from_location_id, "{$field}.from_location_id", $document);
        $to = $type->destinationType() !== null
            ? Location::system($type->destinationType())->id
            : $this->internalLocation($to ?? $document->to_location_id, "{$field}.to_location_id", $document);

        if ($from === $to) {
            throw new StockRuleException('Choose a different destination than the source location.', "{$field}.to_location_id");
        }

        return [$from, $to];
    }

    private function internalLocation(?int $id, string $field, ?StockDocument $document = null): int
    {
        $location = $id === null ? null : Location::query()
            ->where('company_id', Company::current()->id)
            ->whereIn('type', [LocationType::Internal, LocationType::Subcontractor])
            ->where('status', RecordStatus::Active)
            ->find($id);

        if ($location === null || ($location->isSubcontractor() && ! $this->allowsSubcontractor($document, $location))) {
            throw new StockRuleException('Choose an active warehouse location.', $field);
        }

        return $location->id;
    }

    /**
     * Subcontractor locations only on documents of the subcontract flows (source = a subcontract production order,
     * that order's consume location, transfer / scrap / production issue) and on count adjustments of a stock count.
     */
    private function allowsSubcontractor(?StockDocument $document, Location $location): bool
    {
        if ($document === null || $document->source_type === null || $document->source_id === null) {
            return false;
        }

        if ($document->source_type === (new StockCount)->getMorphClass()) {
            return $document->doc_type === DocumentType::CountAdjustment;
        }

        if ($document->source_type !== (new ProductionOrder)->getMorphClass()
            || ! in_array($document->doc_type, [DocumentType::Transfer, DocumentType::Scrap, DocumentType::ProductionIssue], true)) {
            return false;
        }

        $order = ProductionOrder::query()->find($document->source_id);

        return $order !== null
            && $order->order_type === ProductionOrderType::Subcontract
            && $order->consume_location_id === $location->id;
    }

    private function isSystemLocation(int $id): bool
    {
        return Location::query()->whereKey($id)->where('is_system', true)->exists();
    }

    private function lineLot(Item $item, ?int $lotId, string $field): ?Lot
    {
        if ($lotId === null || ! $item->isLotTracked()) {
            return null;
        }

        return Lot::query()->where('item_id', $item->id)->find($lotId)
            ?? throw new StockRuleException("Select a lot of {$item->sku}.", $field);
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
