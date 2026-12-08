<?php

namespace App\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Enums\ItemType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\UomConverter;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\BomStatus;
use App\Models\ApprovalStep;
use App\Models\Bom;
use App\Models\Company;
use App\Models\Department;
use App\Models\DropshipConfirmation;
use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseOrderRevision;
use App\Models\PurchaseRequestLine;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Uom;
use App\Models\User;
use App\Models\VendorReturn;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RevisionStatus;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\Enums\VatStatus;
use App\Purchasing\Enums\VatType;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchase order lifecycle: draft → for approval → approved → sent, amendments (revision n+1
 * through approval, applied only when approved) and cancellation.
 *
 * Payload (create, update, amend):
 * {supplier_id, order_date, expected_date?, department_id?, ship_to_location_id?, currency?, fx_rate?,
 *  payment_terms_days?, notes?, lines: [{id?, request_line_id?, line_type, item_id?, description?, expense_account?, asset_class?, bom_id?,
 *  deliver_to_location_id?, qty, uom_id?, uom_label?, unit_price, vat_type?, ewt_atc?, expected_date?}]}
 *
 * @phpstan-type LineSnapshot array{id: int|null, request_line_id: int|null, agreement_line_id: int|null, line_no: int, line_type: string, item_id: int|null, description: string, expense_account: string|null, asset_class: string|null, bom_id: int|null, deliver_to_location_id: int|null, qty_ordered: string, uom_id: int|null, uom_label: string|null, unit_price: string, amount: string, vat_type: string, vat_amount: string, ewt_atc: string|null, ewt_rate: string|null, ewt_amount: string, expected_date: string|null}
 * @phpstan-type Header array{supplier_id: int, order_date: string, expected_date: string|null, department_id: int|null, ship_to_location_id: int|null, currency: string, fx_rate: string, payment_terms_days: int, match_mode: string, notes: string|null, is_dropship?: bool, dropship_customer_name?: string|null, dropship_contact?: string|null, dropship_phone?: string|null, dropship_address?: string|null, dropship_customer_ref?: string|null}
 * @phpstan-type Totals array{subtotal: string, vatable_amount: string, zero_rated_amount: string, exempt_amount: string, vat_amount: string, total: string, ewt_amount: string, net_payable: string}
 * @phpstan-type Snapshot array{header: Header, lines: list<LineSnapshot>, totals: Totals}
 */
class PurchaseOrderService
{
    public const string PREFIX = 'PUR';

    public const string SENT_EDIT_MESSAGE = 'Sent purchase orders cannot be edited. Create an amendment.';

    public const string RECEIVED_CANCEL_MESSAGE = 'Received purchase orders cannot be cancelled; close the remaining qty instead.';

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly PurchasingNumberer $numberer,
        private readonly UomConverter $converter,
        private readonly PurchaseRequestConversion $conversion,
        private readonly AgreementCallOffs $callOffs,
    ) {}

    /** @param array<string, mixed> $data */
    public function createDraft(User $user, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($user, $data): PurchaseOrder {
            $settings = PurchasingSetting::current();
            $companyId = Company::current()->id;
            $snapshot = $this->build($data, $settings);

            $order = new PurchaseOrder;
            $order->company_id = $companyId;
            $order->number = $this->numberer->next(self::PREFIX, $companyId, now()->year);
            $order->status = PurchaseOrderStatus::Draft;
            $order->revision = 1;
            $order->buyer_id = $user->id;
            $order->created_by = $user->id;
            $order->updated_by = $user->id;
            $this->applyHeader($order, $snapshot);
            $order->save();
            $this->syncLines($order, $snapshot['lines']);
            $this->conversion->refresh($this->conversion->requestIdsOfOrder($order->id));

            ActivityLogger::record('purchase_order.created', $order, "Created purchase order {$order->number}.", [
                'after' => ['total' => $order->total, 'lines' => count($snapshot['lines'])],
            ]);

            return $order;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $data */
    public function updateDraft(PurchaseOrder $order, User $user, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $user, $data): PurchaseOrder {
            $order = $this->lock($order);
            $this->assertDraft($order);
            $before = ['total' => $order->total, 'supplier_id' => $order->supplier_id];
            $requestIds = $this->conversion->requestIdsOfOrder($order->id);

            $snapshot = $this->build($data, PurchasingSetting::current(), $order);
            $this->applyHeader($order, $snapshot);
            $order->updated_by = $user->id;
            $order->save();
            $this->syncLines($order, $snapshot['lines']);
            $this->conversion->refresh([...$requestIds, ...$this->conversion->requestIdsOfOrder($order->id)]);

            ActivityLogger::record('purchase_order.updated', $order, "Updated purchase order {$order->number}.", [
                'before' => $before,
                'after' => ['total' => $order->total, 'supplier_id' => $order->supplier_id],
            ]);

            return $order;
        }, attempts: 3);
    }

    public function submit(PurchaseOrder $order, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $user): PurchaseOrder {
            $order = $this->lock($order);
            $this->assertDraft($order);

            if (! $order->lines()->exists()) {
                throw new DocumentStateException('Add at least one line before submitting.', 'lines');
            }

            $order->status = PurchaseOrderStatus::ForApproval;
            $order->submitted_at = now();
            $order->submitted_by = $user->id;
            $order->updated_by = $user->id;
            $order->save();

            ActivityLogger::record('purchase_order.submitted', $order, "Submitted purchase order {$order->number} for approval.", [
                'before' => ['status' => PurchaseOrderStatus::Draft->value],
                'after' => ['status' => PurchaseOrderStatus::ForApproval->value],
            ]);

            $this->approvals->start($order);

            return $order;
        }, attempts: 3);
    }

    /**
     * Called by the approval engine (inside its transaction) after the last step is approved.
     */
    public function applyApproval(PurchaseOrder $order, User $approver): void
    {
        $order = $this->lock($order);

        if ($order->pending_revision !== null) {
            $this->applyAmendment($order, $approver);

            return;
        }

        $this->assertForApproval($order);

        // An approved revision is a permanent record: never overwrite one.
        if (PurchaseOrderRevision::query()->where('purchase_order_id', $order->id)->where('revision', $order->revision)->exists()) {
            throw new DocumentStateException("Revision {$order->revision} of {$order->number} is already recorded and cannot be replaced.");
        }

        $order->status = PurchaseOrderStatus::Approved;
        $order->approved_at = now();
        $order->save();
        $this->callOffs->onApproved($order);
        app(SubcontractService::class)->onApproved($order, $approver);

        $revision = new PurchaseOrderRevision([
            'revision' => $order->revision,
            'status' => RevisionStatus::Approved,
            'snapshot' => $this->snapshot($order),
        ]);
        $revision->purchase_order_id = $order->id;
        $revision->created_by = $order->created_by;
        $revision->approved_by = $approver->id;
        $revision->approved_at = now();
        $revision->save();

        ActivityLogger::record('purchase_order.approved', $order, "Purchase order {$order->number} approved.", [
            'before' => ['status' => PurchaseOrderStatus::ForApproval->value],
            'after' => ['status' => PurchaseOrderStatus::Approved->value],
            'revision' => $order->revision,
        ]);
    }

    /**
     * Called by the approval engine (inside its transaction) when a step is rejected.
     * A rejected order goes back to draft; a rejected amendment leaves the order unchanged.
     */
    public function applyRejection(PurchaseOrder $order, User $approver, string $comment): void
    {
        $order = $this->lock($order);

        if ($order->pending_revision !== null) {
            $revision = $this->pendingRevision($order);
            $revision->status = RevisionStatus::Rejected;
            $revision->save();

            $number = $order->pending_revision;
            $order->pending_revision = null;
            $order->save();
            $order->unsetRelation('pendingRevision');

            ActivityLogger::record('purchase_order.amendment_rejected', $order, "Amendment Rev {$number} of {$order->number} rejected; the order is unchanged.", [
                'revision' => $number,
                'comment' => $comment,
            ]);

            return;
        }

        $this->assertForApproval($order);
        $order->status = PurchaseOrderStatus::Draft;
        $order->save();

        ActivityLogger::record('purchase_order.rejected', $order, "Purchase order {$order->number} rejected and returned to draft.", [
            'before' => ['status' => PurchaseOrderStatus::ForApproval->value],
            'after' => ['status' => PurchaseOrderStatus::Draft->value],
            'comment' => $comment,
        ]);
    }

    public function send(PurchaseOrder $order, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $user): PurchaseOrder {
            $order = $this->lock($order);

            if ($order->status !== PurchaseOrderStatus::Approved) {
                throw new DocumentStateException('Only approved purchase orders can be sent.');
            }

            $order->status = PurchaseOrderStatus::Sent;
            $order->sent_at = now();
            $order->updated_by = $user->id;
            $order->save();

            ActivityLogger::record('purchase_order.sent', $order, "Sent purchase order {$order->number} to the supplier.", [
                'before' => ['status' => PurchaseOrderStatus::Approved->value],
                'after' => ['status' => PurchaseOrderStatus::Sent->value],
            ]);

            return $order;
        }, attempts: 3);
    }

    /**
     * Propose a change to a sent order: a new revision that goes through approval with the new total.
     * Nothing on the order changes until the amendment is approved.
     *
     * @param  array<string, mixed>  $data
     */
    public function amend(PurchaseOrder $order, User $user, array $data, ?string $changeNote): PurchaseOrderRevision
    {
        return DB::transaction(function () use ($order, $user, $data, $changeNote): PurchaseOrderRevision {
            $order = $this->lock($order);

            if (! $order->isAmendable()) {
                throw new DocumentStateException('Only sent purchase orders can be amended. Edit the draft instead.');
            }

            if ($order->pending_revision !== null) {
                throw new DocumentStateException("Amendment Rev {$order->pending_revision} is still waiting for approval.");
            }

            $snapshot = $this->build($data, PurchasingSetting::current(), $order, amending: true);
            $number = (int) PurchaseOrderRevision::query()->where('purchase_order_id', $order->id)->max('revision');
            $number = max($number, $order->revision) + 1;
            $note = $changeNote === null ? null : trim($changeNote);

            $revision = new PurchaseOrderRevision([
                'revision' => $number,
                'status' => RevisionStatus::ForApproval,
                'snapshot' => $snapshot,
                'change_note' => $note === '' ? null : $note,
            ]);
            $revision->purchase_order_id = $order->id;
            $revision->created_by = $user->id;
            $revision->save();

            $order->pending_revision = $number;
            $order->updated_by = $user->id;
            $order->save();
            $order->unsetRelation('pendingRevision');

            ActivityLogger::record('purchase_order.amendment_requested', $order, "Requested amendment Rev {$number} of {$order->number}.", [
                'revision' => $number,
                'before' => ['total' => $order->total],
                'after' => ['total' => $snapshot['totals']['total']],
                'change_note' => $revision->change_note,
            ]);

            $this->approvals->start($order);

            return $revision;
        }, attempts: 3);
    }

    public function cancel(PurchaseOrder $order, User $user, string $reason): PurchaseOrder
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for cancelling.']);
        }

        return DB::transaction(function () use ($order, $user, $reason): PurchaseOrder {
            $order = $this->lock($order);
            $cancellable = [PurchaseOrderStatus::Draft, PurchaseOrderStatus::ForApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent];
            $received = $order->lines()->where('qty_received', '>', 0)->exists();

            if ($received || $order->status === PurchaseOrderStatus::PartiallyReceived || $order->status === PurchaseOrderStatus::Received) {
                throw new DocumentStateException(self::RECEIVED_CANCEL_MESSAGE);
            }

            if (! in_array($order->status, $cancellable, true)) {
                throw new DocumentStateException("A {$order->status->label()} purchase order cannot be cancelled.");
            }

            $lineIds = $order->lines()->select('id');
            $invoice = SupplierInvoice::query()
                ->where('status', '!=', SupplierInvoiceStatus::Voided->value)
                ->whereHas('lines', fn ($query) => $query->whereIn('purchase_order_line_id', $lineIds))
                ->orderBy('id')
                ->first();

            if ($invoice !== null) {
                throw new DocumentStateException("Supplier invoice {$invoice->number} is recorded against {$order->number}; void it before cancelling the order.");
            }

            $return = VendorReturn::query()
                ->where('purchase_order_id', $order->id)
                ->where('status', '!=', VendorReturnStatus::Cancelled->value)
                ->orderBy('id')
                ->first();

            if ($return !== null) {
                throw new DocumentStateException("Return {$return->number} references {$order->number}; it cannot be cancelled.");
            }

            $before = $order->status;
            app(SubcontractService::class)->onCancelled($order, $user);
            $this->callOffs->onCancelled($order);

            ApprovalStep::query()
                ->where('company_id', $order->company_id)
                ->where('document_type', ApprovalDocumentType::PurchaseOrder)
                ->where('document_id', $order->id)
                ->whereIn('status', [ApprovalStepStatus::Waiting, ApprovalStepStatus::Pending])
                ->update(['status' => ApprovalStepStatus::Skipped->value, 'updated_at' => now()]);

            if ($order->pending_revision !== null) {
                $revision = $this->pendingRevision($order);
                $revision->status = RevisionStatus::Rejected;
                $revision->save();
                $order->pending_revision = null;
            }

            $order->status = PurchaseOrderStatus::Cancelled;
            $order->void_reason = $reason;
            $order->cancelled_at = now();
            $order->cancelled_by = $user->id;
            $order->updated_by = $user->id;
            $order->save();
            $this->conversion->refresh($this->conversion->requestIdsOfOrder($order->id));

            ActivityLogger::record('purchase_order.cancelled', $order, "Cancelled purchase order {$order->number}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => PurchaseOrderStatus::Cancelled->value],
                'reason' => $reason,
            ]);

            return $order;
        }, attempts: 3);
    }

    /**
     * The order as stored: header, lines and totals.
     *
     * @return Snapshot
     */
    public function snapshot(PurchaseOrder $order): array
    {
        $lines = [];

        foreach ($order->lines()->get() as $line) {
            $lines[] = [
                'id' => $line->id,
                'request_line_id' => $line->request_line_id,
                'agreement_line_id' => $line->agreement_line_id,
                'line_no' => $line->line_no,
                'line_type' => $line->line_type->value,
                'item_id' => $line->item_id,
                'description' => $line->description,
                'expense_account' => $line->expense_account,
                'asset_class' => $line->asset_class,
                'bom_id' => $line->bom_id,
                'deliver_to_location_id' => $line->deliver_to_location_id,
                'qty_ordered' => $line->qty_ordered,
                'uom_id' => $line->uom_id,
                'uom_label' => $line->uom_label,
                'unit_price' => $line->unit_price,
                'amount' => $line->amount,
                'vat_type' => $line->vat_type->value,
                'vat_amount' => $line->vat_amount,
                'ewt_atc' => $line->ewt_atc,
                'ewt_rate' => $line->ewt_rate,
                'ewt_amount' => $line->ewt_amount,
                'expected_date' => $line->expected_date?->toDateString(),
            ];
        }

        return [
            'header' => [
                'supplier_id' => $order->supplier_id,
                'order_date' => $order->order_date->toDateString(),
                'expected_date' => $order->expected_date?->toDateString(),
                'department_id' => $order->department_id,
                'ship_to_location_id' => $order->ship_to_location_id,
                'currency' => $order->currency,
                'fx_rate' => $order->fx_rate,
                'payment_terms_days' => $order->payment_terms_days,
                'match_mode' => $order->match_mode->value,
                'notes' => $order->notes,
                'is_dropship' => $order->is_dropship,
                'dropship_customer_name' => $order->dropship_customer_name,
                'dropship_contact' => $order->dropship_contact,
                'dropship_phone' => $order->dropship_phone,
                'dropship_address' => $order->dropship_address,
                'dropship_customer_ref' => $order->dropship_customer_ref,
            ],
            'lines' => $lines,
            'totals' => [
                'subtotal' => $order->subtotal,
                'vatable_amount' => $order->vatable_amount,
                'zero_rated_amount' => $order->zero_rated_amount,
                'exempt_amount' => $order->exempt_amount,
                'vat_amount' => $order->vat_amount,
                'total' => $order->total,
                'ewt_amount' => $order->ewt_amount,
                'net_payable' => $order->net_payable,
            ],
        ];
    }

    private function applyAmendment(PurchaseOrder $order, User $approver): void
    {
        $revision = $this->pendingRevision($order);
        /** @var Snapshot $proposed */
        $proposed = $revision->snapshot;
        $snapshot = $this->repriced($proposed, $order, PurchasingSetting::current());
        $before = $order->total;

        $this->assertReceiptsKept($order, $snapshot['lines']);

        // Deliveries recorded since the amendment was raised keep the order's kind of receiving.
        if (($refusal = $this->dropshipFlipRefusal($order, (bool) ($snapshot['header']['is_dropship'] ?? false))) !== null) {
            throw new DocumentStateException($refusal, 'is_dropship');
        }

        $this->callOffs->onAmended($order, $snapshot['lines']);
        $requestIds = $this->conversion->requestIdsOfOrder($order->id);
        $this->applyHeader($order, $snapshot);
        $order->revision = $revision->revision;
        $order->pending_revision = null;
        $order->save();
        $order->unsetRelation('pendingRevision');
        app(SubcontractService::class)->beforeAmendment($order, $snapshot['lines'], $approver);
        $this->syncLines($order, $snapshot['lines']);
        app(SubcontractService::class)->afterAmendment($order, $approver);
        // A qty cut down to what is already received can complete the order.
        app(PurchaseOrderProgress::class)->refreshStatus($order);
        $this->conversion->refresh([...$requestIds, ...$this->conversion->requestIdsOfOrder($order->id)]);

        $revision->status = RevisionStatus::Approved;
        $revision->snapshot = $this->snapshot($order);
        $revision->approved_by = $approver->id;
        $revision->approved_at = now();
        $revision->save();

        ActivityLogger::record('purchase_order.amended', $order, "Amendment Rev {$revision->revision} of {$order->number} approved and applied.", [
            'revision' => $revision->revision,
            'before' => ['total' => $before],
            'after' => ['total' => $order->total],
        ]);
    }

    private function pendingRevision(PurchaseOrder $order): PurchaseOrderRevision
    {
        $revision = PurchaseOrderRevision::query()
            ->where('purchase_order_id', $order->id)
            ->where('revision', $order->pending_revision)
            ->lockForUpdate()
            ->firstOrFail();

        if ($revision->status !== RevisionStatus::ForApproval) {
            throw new DocumentStateException("Amendment Rev {$revision->revision} of {$order->number} is not waiting for approval.");
        }

        return $revision;
    }

    /** The approval engine only finishes orders that are still waiting for approval. */
    private function assertForApproval(PurchaseOrder $order): void
    {
        if ($order->status !== PurchaseOrderStatus::ForApproval) {
            throw new DocumentStateException("Purchase order {$order->number} is {$order->status->label()}, not waiting for approval.");
        }
    }

    private function lock(PurchaseOrder $order): PurchaseOrder
    {
        return PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function assertDraft(PurchaseOrder $order): void
    {
        if ($order->isDraft()) {
            return;
        }

        throw new DocumentStateException(match ($order->status) {
            PurchaseOrderStatus::ForApproval => 'This purchase order is waiting for approval and cannot be edited.',
            PurchaseOrderStatus::Approved => 'Approved purchase orders cannot be edited. Send it, or cancel and raise a new one.',
            PurchaseOrderStatus::Cancelled => 'Cancelled purchase orders cannot be edited.',
            default => self::SENT_EDIT_MESSAGE,
        });
    }

    /** @param Snapshot $snapshot */
    private function applyHeader(PurchaseOrder $order, array $snapshot): void
    {
        $header = $snapshot['header'];
        $totals = $snapshot['totals'];

        $order->fill([
            'supplier_id' => $header['supplier_id'],
            'order_date' => $header['order_date'],
            'expected_date' => $header['expected_date'],
            'department_id' => $header['department_id'],
            'ship_to_location_id' => $header['ship_to_location_id'],
            'currency' => $header['currency'],
            'fx_rate' => $header['fx_rate'],
            'payment_terms_days' => $header['payment_terms_days'],
            'match_mode' => $header['match_mode'],
            'notes' => $header['notes'],
            'is_dropship' => $header['is_dropship'] ?? false,
            'dropship_customer_name' => $header['dropship_customer_name'] ?? null,
            'dropship_contact' => $header['dropship_contact'] ?? null,
            'dropship_phone' => $header['dropship_phone'] ?? null,
            'dropship_address' => $header['dropship_address'] ?? null,
            'dropship_customer_ref' => $header['dropship_customer_ref'] ?? null,
        ]);

        // The VAT basis is a snapshot taken while the order is a draft; it is frozen once the order is sent.
        if (! $order->exists || $order->isDraft()) {
            $order->prices_include_vat = PurchasingSetting::current()->prices_include_vat;
        }

        foreach ($totals as $field => $value) {
            $order->{$field} = $value;
        }
    }

    /**
     * Make the order's lines match the given lines: update by id, add new ones, remove the rest.
     *
     * @param  list<LineSnapshot>  $lines
     */
    private function syncLines(PurchaseOrder $order, array $lines): void
    {
        $existing = $order->lines()->get()->keyBy('id');
        $kept = [];

        foreach ($lines as $position => $values) {
            $line = $values['id'] !== null ? $existing->get($values['id']) : null;
            $line ??= new PurchaseOrderLine;
            $line->purchase_order_id = $order->id;
            $line->request_line_id = $values['request_line_id'] ?? null;
            $line->agreement_line_id = $values['agreement_line_id'] ?? null;
            $line->fill([
                'line_no' => $position + 1,
                'line_type' => $values['line_type'],
                'item_id' => $values['item_id'],
                'description' => $values['description'],
                'expense_account' => $values['expense_account'],
                'asset_class' => $values['asset_class'],
                'bom_id' => $values['bom_id'] ?? null,
                'deliver_to_location_id' => $values['deliver_to_location_id'],
                'qty_ordered' => $values['qty_ordered'],
                'uom_id' => $values['uom_id'],
                'uom_label' => $values['uom_label'],
                'unit_price' => $values['unit_price'],
                'amount' => $values['amount'],
                'vat_type' => $values['vat_type'],
                'vat_amount' => $values['vat_amount'],
                'ewt_atc' => $values['ewt_atc'],
                'ewt_rate' => $values['ewt_rate'],
                'ewt_amount' => $values['ewt_amount'],
                'expected_date' => $values['expected_date'],
            ]);
            $line->save();
            $kept[] = $line->id;
        }

        PurchaseOrderLine::query()
            ->where('purchase_order_id', $order->id)
            ->whereNotIn('id', $kept)
            ->delete();

        $order->unsetRelation('lines');
    }

    /**
     * Receipts recorded since the amendment was raised must still fit it.
     *
     * @param  list<LineSnapshot>  $lines
     */
    private function assertReceiptsKept(PurchaseOrder $order, array $lines): void
    {
        $proposed = [];

        foreach ($lines as $line) {
            if ($line['id'] !== null) {
                $proposed[$line['id']] = $line;
            }
        }

        foreach ($order->lines()->get() as $live) {
            $touched = BigDecimal::of($live->qty_received)->isPositive() || BigDecimal::of($live->qty_invoiced)->isPositive();
            $line = $proposed[$live->id] ?? null;

            if ($touched && $line === null) {
                throw new DocumentStateException("Line {$live->line_no} has been received and cannot be removed.");
            }

            if ($line !== null && BigDecimal::of($line['qty_ordered'])->isLessThan($live->qty_received)) {
                throw new DocumentStateException("Line {$live->line_no}: the ordered qty cannot go below the {$live->qty_received} already received.");
            }
        }
    }

    /**
     * Validate a payload against the business rules and turn it into a snapshot with amounts.
     *
     * @param  array<string, mixed>  $data
     * @return Snapshot
     */
    private function build(array $data, PurchasingSetting $settings, ?PurchaseOrder $order = null, bool $amending = false): array
    {
        $errors = [];
        $companyId = Company::current()->id;

        $supplierId = $amending && $order !== null ? $order->supplier_id : $this->intOrNull($data['supplier_id'] ?? null);
        $supplier = $supplierId === null ? null : Supplier::query()->where('company_id', $companyId)->find($supplierId);

        if ($supplier === null) {
            throw ValidationException::withMessages(['supplier_id' => 'Choose a supplier.']);
        }

        if ($supplier->isArchived() && ! ($order !== null && $order->supplier_id === $supplier->id)) {
            $errors['supplier_id'] = 'This supplier is archived. Choose an active supplier.';
        }

        $departmentId = $this->intOrNull($data['department_id'] ?? null);

        if ($departmentId !== null && ! Department::query()->where('company_id', $companyId)->whereKey($departmentId)->where('status', 'active')->exists()) {
            $errors['department_id'] = 'Choose an active department.';
        }

        $shipToId = $this->intOrNull($data['ship_to_location_id'] ?? null);

        if ($shipToId !== null && ! $this->isInternalLocation($shipToId)) {
            $errors['ship_to_location_id'] = 'Choose an active warehouse location.';
        }

        [$currency, $fxRate] = $this->currency($data, $settings, $supplier, $errors);

        $orderDate = $data['order_date'] ?? ($order?->order_date->toDateString() ?? now()->toDateString());
        $terms = $this->intOrNull($data['payment_terms_days'] ?? null) ?? ($order !== null && $order->supplier_id === $supplier->id ? $order->payment_terms_days : $supplier->payment_terms_days);
        $matchMode = $order !== null && $order->supplier_id === $supplier->id ? $order->match_mode->value : $supplier->match_mode->value;
        $notes = isset($data['notes']) && is_string($data['notes']) && trim($data['notes']) !== '' ? trim($data['notes']) : null;

        $rawLines = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
        $existing = $order?->lines()->get()->keyBy('id');
        $lines = [];

        foreach ($rawLines as $position => $raw) {
            $lines[] = $this->line(is_array($raw) ? $raw : [], $position, $settings, $supplier, $existing, $amending, $errors, $order);
        }

        $dropship = $this->dropship($data, $settings, $order, $lines, $errors);

        if ($order !== null && $order->exists && ($refusal = $this->dropshipFlipRefusal($order, $dropship['is_dropship'])) !== null) {
            $errors['is_dropship'] = $refusal;
        }

        $lines = $this->callOffs->check($lines, $supplier, $currency, is_string($orderDate) ? $orderDate : now()->toDateString(), $order, $amending, $errors);
        $linked = [];

        foreach ($lines as $position => $line) {
            if ($line['request_line_id'] === null) {
                continue;
            }

            if (isset($linked[$line['request_line_id']])) {
                $errors["lines.{$position}.request_line_id"] = 'This purchase request line is already on another line of this order.';
            }

            $linked[$line['request_line_id']] = true;
        }

        if ($amending && $existing !== null) {
            $proposedIds = array_filter(array_map(fn (array $line): ?int => $line['id'], $lines));

            foreach ($existing as $live) {
                $touched = BigDecimal::of($live->qty_received)->isPositive() || BigDecimal::of($live->qty_invoiced)->isPositive();

                if ($touched && ! in_array($live->id, $proposedIds, true)) {
                    $errors['lines'] = "Line {$live->line_no} has been received and cannot be removed.";
                }
            }
        }

        if ($amending && $lines === []) {
            $errors['lines'] = 'An amendment needs at least one line. Cancel the order instead.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // A draft is priced under today's setting; a sent order keeps the basis it was priced under.
        $includesVat = $order !== null && $order->exists && ! $order->isDraft() ? $order->prices_include_vat : $settings->prices_include_vat;
        [$priced, $totals] = $this->price($lines, $settings, $includesVat);

        return [
            'header' => [
                'supplier_id' => $supplier->id,
                'order_date' => is_string($orderDate) ? Carbon::parse($orderDate)->toDateString() : now()->toDateString(),
                'expected_date' => $this->dateOrNull($data['expected_date'] ?? null),
                'department_id' => $departmentId,
                'ship_to_location_id' => $shipToId,
                'currency' => $currency,
                'fx_rate' => $fxRate,
                'payment_terms_days' => $terms,
                'match_mode' => $matchMode,
                'notes' => $notes,
                ...$dropship,
            ],
            'lines' => $priced,
            'totals' => $totals,
        ];
    }

    /**
     * The drop-ship header fields. Switched off in settings, the flag is refused (an order that is
     * already drop-ship keeps its stored details while the payload leaves the flag out); ticked, it
     * needs the customer name and address and stock lines only.
     *
     * @param  list<LineSnapshot>  $lines
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $errors
     * @return array{is_dropship: bool, dropship_customer_name: string|null, dropship_contact: string|null, dropship_phone: string|null, dropship_address: string|null, dropship_customer_ref: string|null}
     */
    private function dropship(array $data, PurchasingSetting $settings, ?PurchaseOrder $order, array $lines, array &$errors): array
    {
        $none = ['is_dropship' => false, 'dropship_customer_name' => null, 'dropship_contact' => null, 'dropship_phone' => null, 'dropship_address' => null, 'dropship_customer_ref' => null];
        $enabled = $settings->enabled(PurchasingFeature::Dropship);

        if (! array_key_exists('is_dropship', $data) && $order !== null && $order->is_dropship) {
            return [
                'is_dropship' => true,
                'dropship_customer_name' => $order->dropship_customer_name,
                'dropship_contact' => $order->dropship_contact,
                'dropship_phone' => $order->dropship_phone,
                'dropship_address' => $order->dropship_address,
                'dropship_customer_ref' => $order->dropship_customer_ref,
            ];
        }

        if (! filter_var($data['is_dropship'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return $none;
        }

        if (! $enabled) {
            $errors['is_dropship'] = 'Drop-ship is switched off in Purchasing settings.';

            return $none;
        }

        $fields = [
            'dropship_customer_name' => $this->stringOrNull($data['dropship_customer_name'] ?? null, 150),
            'dropship_contact' => $this->stringOrNull($data['dropship_contact'] ?? null, 150),
            'dropship_phone' => $this->stringOrNull($data['dropship_phone'] ?? null, 50),
            'dropship_address' => $this->stringOrNull($data['dropship_address'] ?? null, 1000),
            'dropship_customer_ref' => $this->stringOrNull($data['dropship_customer_ref'] ?? null, 100),
        ];

        if ($fields['dropship_customer_name'] === null) {
            $errors['dropship_customer_name'] = 'Enter the customer name.';
        }

        if ($fields['dropship_address'] === null) {
            $errors['dropship_address'] = 'Enter the delivery address.';
        }

        foreach ($lines as $position => $line) {
            if ($line['line_type'] !== LineType::Stock->value) {
                $errors["lines.{$position}.line_type"] = 'Drop-ship orders take stock lines only.';
            }
        }

        return ['is_dropship' => true, ...$fields];
    }

    /**
     * Why the order cannot switch between drop-ship and regular receiving, or null when it can (or does not
     * switch): once goods were received or a delivery to the customer was confirmed (even a reversed one), goods
     * receipts would become unreturnable or goods could be both received and delivered.
     */
    private function dropshipFlipRefusal(PurchaseOrder $order, bool $dropship): ?string
    {
        if ($dropship === $order->is_dropship) {
            return null;
        }

        $received = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->where('qty_received', '>', 0)->exists();

        if (! $received && ! DropshipConfirmation::query()->where('purchase_order_id', $order->id)->exists()) {
            return null;
        }

        return $order->is_dropship
            ? "Deliveries to the customer were already confirmed on {$order->number}, so it stays a drop-ship order."
            : "Goods were already received on {$order->number}, so it cannot become a drop-ship order.";
    }

    /**
     * Line amounts and order totals under the given VAT basis and the settings' EWT switch.
     *
     * @param  list<LineSnapshot>  $lines
     * @return array{list<LineSnapshot>, Totals}
     */
    private function price(array $lines, PurchasingSetting $settings, bool $pricesIncludeVat): array
    {
        $calculation = (new PurchaseOrderCalculator($pricesIncludeVat, $settings->ewt_enabled))->calculate(array_map(fn (array $line): array => [
            'qty' => $line['qty_ordered'],
            'unit_price' => $line['unit_price'],
            'vat_type' => $line['vat_type'],
            'ewt_rate' => $line['ewt_rate'],
        ], $lines));

        $priced = [];

        foreach ($lines as $position => $line) {
            $result = $calculation['lines'][$position];
            $priced[] = [
                ...$line,
                'amount' => $result['amount'],
                'vat_amount' => $result['vat_amount'],
                'ewt_amount' => $result['ewt_amount'],
            ];
        }

        return [$priced, $calculation['totals']];
    }

    /**
     * The amendment re-checked and re-priced under today's settings, since settings may have
     * changed between the request and its approval: no new stock lines while stock lines are
     * off, pesos at 1 while multi-currency is off, amounts recalculated with the current VAT
     * and EWT switches.
     *
     * @param  Snapshot  $snapshot
     * @return Snapshot
     */
    private function repriced(array $snapshot, PurchaseOrder $order, PurchasingSetting $settings): array
    {
        if (! $settings->enabled(PurchasingFeature::StockLines)) {
            $live = $order->lines()->get()->keyBy('id');

            foreach ($snapshot['lines'] as $position => $line) {
                $existing = $line['id'] === null ? null : $live->get($line['id']);

                if ($line['line_type'] === LineType::Stock->value && $existing?->line_type !== LineType::Stock) {
                    throw new DocumentStateException('Line '.($position + 1).' adds a stock line, but stock lines are switched off in Purchasing settings. Reject this amendment and raise a new one.');
                }
            }
        }

        if (! $settings->enabled(PurchasingFeature::Subcontracting)) {
            $live = $order->lines()->get()->keyBy('id');

            foreach ($snapshot['lines'] as $position => $line) {
                $existing = $line['id'] === null ? null : $live->get($line['id']);

                if ($line['line_type'] === LineType::Subcontract->value && $existing?->line_type !== LineType::Subcontract) {
                    throw new DocumentStateException('Line '.($position + 1).' adds a subcontract line, but subcontracting is switched off in Purchasing settings. Reject this amendment and raise a new one.');
                }
            }
        }

        if (! $settings->enabled(PurchasingFeature::MultiCurrency)) {
            $snapshot['header']['currency'] = 'PHP';
            $snapshot['header']['fx_rate'] = '1';
        }

        [$snapshot['lines'], $snapshot['totals']] = $this->price($snapshot['lines'], $settings, $order->prices_include_vat);

        return $snapshot;
    }

    /**
     * Currency and rate; forced to PHP @ 1 while multi-currency is off.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $errors
     * @return array{string, string}
     */
    private function currency(array $data, PurchasingSetting $settings, Supplier $supplier, array &$errors): array
    {
        if (! $settings->enabled(PurchasingFeature::MultiCurrency)) {
            return ['PHP', '1'];
        }

        $currency = $data['currency'] ?? null;
        $currency = is_string($currency) && $currency !== '' ? strtoupper($currency) : $supplier->currency;

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $errors['currency'] = 'Use a three-letter currency code, e.g. USD.';

            return ['PHP', '1'];
        }

        if ($currency === 'PHP') {
            return ['PHP', '1'];
        }

        $rate = $data['fx_rate'] ?? null;

        if (! is_numeric($rate) || BigDecimal::of((string) $rate)->isNegativeOrZero()) {
            $errors['fx_rate'] = 'Enter the exchange rate to pesos.';

            return [$currency, '1'];
        }

        return [$currency, (string) BigDecimal::of((string) $rate)->toScale(6, RoundingMode::HalfUp)];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  Collection<int, PurchaseOrderLine>|null  $existing
     * @param  array<string, string>  $errors
     * @return LineSnapshot
     */
    private function line(array $raw, int $position, PurchasingSetting $settings, Supplier $supplier, $existing, bool $amending, array &$errors, ?PurchaseOrder $order = null): array
    {
        $key = "lines.{$position}";
        $companyId = Company::current()->id;
        $type = LineType::tryFrom(is_string($raw['line_type'] ?? null) ? $raw['line_type'] : '');
        $id = $this->intOrNull($raw['id'] ?? null);
        $live = $id === null ? null : $existing?->get($id);

        if ($id !== null && $live === null) {
            $errors["{$key}.id"] = 'This line does not belong to the purchase order.';
        }

        if ($type === null) {
            $errors["{$key}.line_type"] = 'Choose a line type.';
            $type = LineType::NonStock;
        } elseif ($type === LineType::Stock && ! $settings->enabled(PurchasingFeature::StockLines) && $live?->line_type !== LineType::Stock) {
            // Switching stock lines off stops new stock lines; lines that already are stock keep their type.
            $errors["{$key}.line_type"] = 'Stock lines are switched off in Purchasing settings. Use non-stock, service or asset.';
        } elseif ($type === LineType::Subcontract) {
            // Switching subcontracting off stops new subcontract lines; every subcontract line, kept ones too
            // (the draft's supplier may have changed), needs a supplier flagged as a subcontractor.
            if ($live?->line_type !== LineType::Subcontract && ! $settings->enabled(PurchasingFeature::Subcontracting)) {
                $errors["{$key}.line_type"] = 'Subcontracting is switched off in Purchasing settings.';
            } elseif (! $supplier->is_subcontractor) {
                $errors["{$key}.line_type"] = 'Subcontract lines need a supplier flagged as a subcontractor.';
            }
        }

        $requestLineId = $live !== null ? $live->request_line_id : $this->intOrNull($raw['request_line_id'] ?? null);
        $requestLine = null;

        if ($live === null && $requestLineId !== null) {
            $requestLine = PurchaseRequestLine::query()
                ->with('request')
                ->where('company_id', $companyId)
                ->whereKey($requestLineId)
                ->lockForUpdate()
                ->first();

            if ($requestLine === null) {
                $errors["{$key}.request_line_id"] = 'This purchase request line does not exist.';
                $requestLineId = null;
            } elseif (! in_array($requestLine->request->status, [PurchaseRequestStatus::Approved, PurchaseRequestStatus::Converted], true)) {
                $errors["{$key}.request_line_id"] = "Only approved purchase requests can be converted; {$requestLine->request->number} is not approved.";
            } elseif ($this->conversion->orderedLineIds([$requestLine->id], $order?->id) !== []) {
                $errors["{$key}.request_line_id"] = "This line of {$requestLine->request->number} is already on another purchase order.";
            }
        }

        $qty = $this->decimalOrNull($raw['qty'] ?? null);

        if ($qty === null || $qty->isNegativeOrZero()) {
            $errors["{$key}.qty"] = 'Enter a quantity above zero.';
        }

        $price = $this->decimalOrNull($raw['unit_price'] ?? null);

        if ($price === null || $price->isNegative()) {
            $errors["{$key}.unit_price"] = 'Enter a unit price of zero or more.';
        }

        $itemId = $this->intOrNull($raw['item_id'] ?? null);
        $item = $itemId === null ? null : Item::query()->with('baseUom')->where('company_id', $companyId)->find($itemId);
        $uomId = $this->intOrNull($raw['uom_id'] ?? null);
        $uomLabel = $this->stringOrNull($raw['uom_label'] ?? null, 20);

        if ($itemId !== null && ($item === null || $item->status->value !== 'active' || ! $item->is_purchasable)) {
            $errors["{$key}.item_id"] = 'Choose an active item that can be purchased.';
            $item = null;
        } elseif ($type === LineType::Stock && $item === null) {
            $errors["{$key}.item_id"] = 'Stock lines need an item.';
        } elseif ($type === LineType::Stock && $item->type !== ItemType::Stockable) {
            $errors["{$key}.item_id"] = 'Only stockable items can be bought on a stock line. Use a non-stock line.';
        } elseif ($type === LineType::Subcontract && ($item === null || $item->type !== ItemType::Stockable)) {
            $errors["{$key}.item_id"] = 'Subcontract lines need the finished item, which must be stockable.';
        }

        $bomId = $type === LineType::Subcontract ? $this->subcontractBom($raw, $item, $live, $key, $errors) : null;

        if ($item !== null) {
            $uomId ??= $item->base_uom_id;
            $uom = Uom::query()->where('company_id', $companyId)->find($uomId);

            if ($uom === null) {
                $errors["{$key}.uom_id"] = 'Choose a unit.';
            } else {
                try {
                    $this->converter->factor($item, $uom);
                    $uomLabel = null;
                } catch (UomConversionException $exception) {
                    $errors["{$key}.uom_id"] = $exception->getMessage();
                }
            }
        } else {
            $uomId = null;
        }

        if ($requestLine !== null && $item?->id !== $requestLine->item_id && ! isset($errors["{$key}.request_line_id"])) {
            $errors["{$key}.item_id"] = 'This line comes from a purchase request line; keep its item.';
        }

        $description = $this->stringOrNull($raw['description'] ?? null, 255) ?? $item?->name;

        if ($description === null) {
            $errors["{$key}.description"] = 'Describe what is being bought.';
        }

        $expenseAccount = $this->stringOrNull($raw['expense_account'] ?? null, 100);
        $assetClass = $this->stringOrNull($raw['asset_class'] ?? null, 100);

        if (($type === LineType::NonStock || $type === LineType::Service) && $expenseAccount === null) {
            $errors["{$key}.expense_account"] = 'Non-stock and service lines need an expense account.';
        }

        if ($type === LineType::Asset && $assetClass === null) {
            $errors["{$key}.asset_class"] = 'Asset lines need an asset class.';
        }

        $deliverTo = $this->intOrNull($raw['deliver_to_location_id'] ?? null);

        if ($deliverTo !== null && ! $this->isInternalLocation($deliverTo)) {
            $errors["{$key}.deliver_to_location_id"] = 'Choose an active warehouse location.';
        }

        $vatType = VatType::tryFrom(is_string($raw['vat_type'] ?? null) ? $raw['vat_type'] : '')
            ?? ($supplier->vat_status === VatStatus::NonVat ? VatType::Exempt : VatType::Vatable);

        if (array_key_exists('ewt_atc', $raw)) {
            $atc = $this->stringOrNull($raw['ewt_atc'], 10);
        } else {
            $atc = $type === LineType::Service || $type === LineType::Subcontract ? $supplier->service_ewt_atc : $supplier->default_ewt_atc;
        }

        if ($atc !== null && ! EwtCode::exists($atc)) {
            $errors["{$key}.ewt_atc"] = 'Choose a withholding tax code from the list.';
            $atc = null;
        }

        if ($live !== null && $amending) {
            $received = BigDecimal::of($live->qty_received);

            if ($received->isPositive() && ($live->line_type !== $type || $live->item_id !== $item?->id)) {
                $errors["{$key}.line_type"] = 'This line has been received; its type and item cannot change.';
            }

            if ($qty !== null && $qty->isLessThan($received)) {
                $errors["{$key}.qty"] = "The qty cannot go below the {$live->qty_received} already received.";
            }

            // A new item, BOM or type replaces the line's subcontract order: only while it can still be cancelled.
            $replaced = $type !== LineType::Subcontract || $live->item_id !== $item?->id || $live->bom_id !== $bomId;

            if ($replaced && $live->line_type === LineType::Subcontract && $live->production_order_id !== null && ! isset($errors["{$key}.line_type"])
                && ($refusal = app(SubcontractService::class)->replacementRefusal($live)) !== null) {
                $errors["{$key}.item_id"] = $refusal;
            }
        }

        $agreementLineId = $live !== null && $amending ? $live->agreement_line_id : $this->intOrNull($raw['agreement_line_id'] ?? null);

        return [
            'id' => $live?->id,
            'request_line_id' => $requestLineId,
            'agreement_line_id' => $agreementLineId,
            'line_no' => $position + 1,
            'line_type' => $type->value,
            'item_id' => $item?->id,
            'description' => (string) $description,
            'expense_account' => $type === LineType::Stock ? null : $expenseAccount,
            'asset_class' => $type === LineType::Asset ? $assetClass : null,
            'bom_id' => $bomId,
            'deliver_to_location_id' => $deliverTo,
            'qty_ordered' => $qty === null ? '0' : (string) $qty->toScale(4, RoundingMode::HalfUp),
            'uom_id' => $uomId,
            'uom_label' => $uomLabel,
            'unit_price' => $price === null ? '0' : (string) $price->toScale(6, RoundingMode::HalfUp),
            'amount' => '0',
            'vat_type' => $vatType->value,
            'vat_amount' => '0',
            'ewt_atc' => $atc,
            'ewt_rate' => $atc === null ? null : EwtCode::rate($atc),
            'ewt_amount' => '0',
            'expected_date' => $this->dateOrNull($raw['expected_date'] ?? null),
        ];
    }

    /**
     * The BOM of a subcontract line: the one chosen, else the item's active BOM. It must be the item's and
     * active (a line that already uses an archived version keeps it).
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, string>  $errors
     */
    private function subcontractBom(array $raw, ?Item $item, ?PurchaseOrderLine $live, string $key, array &$errors): ?int
    {
        if ($item === null) {
            return null;
        }

        $bomId = $this->intOrNull($raw['bom_id'] ?? null);

        if ($bomId === null) {
            $bomId = BomService::activeFor($item->id)?->id;

            if ($bomId === null) {
                $errors["{$key}.bom_id"] = 'This item has no active BOM. Activate one in Manufacturing first.';
            }

            return $bomId;
        }

        $bom = Bom::query()->where('company_id', Company::current()->id)->find($bomId);

        if ($bom === null || $bom->item_id !== $item->id) {
            $errors["{$key}.bom_id"] = 'Choose a BOM of the finished item.';
        } elseif ($bom->status !== BomStatus::Active && $live?->bom_id !== $bom->id) {
            $errors["{$key}.bom_id"] = 'Choose an active BOM.';
        }

        return $bomId;
    }

    private function isInternalLocation(int $id): bool
    {
        return Location::query()
            ->where('company_id', Company::current()->id)
            ->whereKey($id)
            ->where('type', LocationType::Internal)
            ->where('status', 'active')
            ->exists();
    }

    private function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private function decimalOrNull(mixed $value): ?BigDecimal
    {
        if (is_int($value) || (is_string($value) && is_numeric($value))) {
            return BigDecimal::of((string) $value);
        }

        // JSON clients may send numbers; take the shortest decimal text of the number.
        if (is_float($value) && is_finite($value)) {
            return BigDecimal::of(rtrim(rtrim(sprintf('%.6F', $value), '0'), '.'));
        }

        return null;
    }

    private function stringOrNull(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }

    private function dateOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value)->toDateString() : null;
    }
}
