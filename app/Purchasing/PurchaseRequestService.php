<?php

namespace App\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Enums\RecordStatus as ItemStatus;
use App\Inventory\Exceptions\DocumentStateException;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Department;
use App\Models\Item;
use App\Models\ItemUomConversion;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseRequestSource;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Purchase request lifecycle: draft, submit to the approval engine, approve, cancel.
 * Inventory replenishment and material planning raise drafts through createFromSuggestions().
 */
class PurchaseRequestService
{
    public function __construct(
        private readonly PurchasingNumberer $numberer,
        private readonly ApprovalService $approvals,
    ) {}

    /**
     * @param  array{department_id?: int|null, needed_by?: string|null, notes?: string|null}  $header
     * @param  list<array<string, mixed>>  $lines
     */
    public function createDraft(array $header, array $lines, User $actor, PurchaseRequestSource $source = PurchaseRequestSource::Manual): PurchaseRequest
    {
        return DB::transaction(function () use ($header, $lines, $actor, $source): PurchaseRequest {
            $request = $this->newDraft($header, $source, $actor->id);
            $this->syncLines($request, $lines);

            ActivityLogger::record('purchase_request.created', $request, "Created purchase request {$request->number}.", [
                'after' => ['source' => $source->value, 'lines' => count($lines)],
            ]);

            return $request->refresh()->load('lines');
        }, attempts: 3);
    }

    /**
     * @param  array{department_id?: int|null, needed_by?: string|null, notes?: string|null}  $header
     * @param  list<array<string, mixed>>  $lines
     * @param  bool  $keepBlankCosts  A blank or absent est_unit_cost keeps the stored one (editors who cannot see prices).
     */
    public function updateDraft(PurchaseRequest $request, array $header, array $lines, User $actor, bool $keepBlankCosts = false): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $header, $lines, $actor, $keepBlankCosts): PurchaseRequest {
            $request = $this->lock($request);
            $this->ensureDraft($request, 'Only draft purchase requests can be edited.');

            $values = $this->headerValues($header);
            if ($values['department_id'] !== $request->department_id) {
                $this->ensureActiveDepartment($request->company_id, $values['department_id']);
            }
            $request->fill($values);
            $request->updated_by = $actor->id;
            $request->save();
            $this->syncLines($request, $lines, $keepBlankCosts);

            ActivityLogger::record('purchase_request.updated', $request, "Updated purchase request {$request->number}.", [
                'after' => ['lines' => count($lines)],
            ]);

            return $request->refresh()->load('lines');
        }, attempts: 3);
    }

    /** Draft → for approval, through the approval matrix on the estimated value. */
    public function submit(PurchaseRequest $request, User $actor): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor): PurchaseRequest {
            $request = $this->lock($request);
            $this->ensureDraft($request, 'Only draft purchase requests can be submitted.');

            if (! $request->lines()->exists()) {
                throw ValidationException::withMessages(['document' => 'Add at least one line before submitting.']);
            }

            $request->status = PurchaseRequestStatus::ForApproval;
            $request->submitted_at = now();
            $request->submitted_by = $actor->id;
            $request->rejection_comment = null;
            $request->created_by ??= $actor->id;
            $request->requested_by ??= $actor->id;
            $request->updated_by = $actor->id;
            $request->save();

            $this->approvals->start($request->load('lines'));

            ActivityLogger::record('purchase_request.submitted', $request, "Submitted purchase request {$request->number} for approval.", [
                'after' => ['amount' => $request->estimatedTotal()],
            ]);

            return $request;
        }, attempts: 3);
    }

    /** Draft, pending or approved requests can be cancelled; open approval steps are skipped. */
    public function cancel(PurchaseRequest $request, User $actor): PurchaseRequest
    {
        return DB::transaction(function () use ($request, $actor): PurchaseRequest {
            $request = $this->lock($request);

            if (! in_array($request->status, [PurchaseRequestStatus::Draft, PurchaseRequestStatus::ForApproval, PurchaseRequestStatus::Approved], true)) {
                throw ValidationException::withMessages(['document' => "A {$request->status->label()} purchase request cannot be cancelled."]);
            }

            $before = $request->status;
            $request->status = PurchaseRequestStatus::Cancelled;
            $request->updated_by = $actor->id;
            $request->save();

            ApprovalStep::query()
                ->where('company_id', $request->company_id)
                ->where('document_type', ApprovalDocumentType::PurchaseRequest)
                ->where('document_id', $request->id)
                ->whereIn('status', [ApprovalStepStatus::Waiting, ApprovalStepStatus::Pending])
                ->update(['status' => ApprovalStepStatus::Skipped->value, 'updated_at' => now()]);

            ActivityLogger::record('purchase_request.cancelled', $request, "Cancelled purchase request {$request->number}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => $request->status->value],
            ]);

            return $request;
        }, attempts: 3);
    }

    /**
     * The API Inventory replenishment and material planning call: one draft request from suggested lines.
     *
     * @param  array<int, array{item_id: int, qty: int|string|null, uom_id: int|null, warehouse_id?: int|null, needed_by?: string|null, est_unit_cost?: int|string|null, source_type?: string|null, source_id?: int|null}>  $lines  validated like manual lines (a missing qty or unit is refused); warehouse_id is not stored on request lines
     * @param  string  $source  a PurchaseRequestSource value
     */
    public function createFromSuggestions(array $lines, string $source): PurchaseRequest
    {
        $sourceCase = PurchaseRequestSource::tryFrom($source)
            ?? throw new InvalidArgumentException("Unknown purchase request source '{$source}'.");

        if ($lines === []) {
            throw new InvalidArgumentException('A purchase request needs at least one suggested line.');
        }

        $actor = Auth::id();

        return DB::transaction(function () use ($lines, $sourceCase, $actor): PurchaseRequest {
            $request = $this->newDraft([], $sourceCase, is_int($actor) ? $actor : null);
            $this->syncLines($request, array_values($lines));

            ActivityLogger::record('purchase_request.created', $request, "Raised purchase request {$request->number} from {$sourceCase->label()}.", [
                'after' => ['source' => $sourceCase->value, 'lines' => count($lines)],
            ]);

            return $request->refresh()->load('lines');
        }, attempts: 3);
    }

    /** Called by the approval engine once the last step is approved. */
    public function markApproved(PurchaseRequest $request, User $approver): void
    {
        $request = $this->lock($request);
        $this->ensureForApproval($request);
        $request->status = PurchaseRequestStatus::Approved;
        $request->approved_by = $approver->id;
        $request->approved_at = now();
        $request->save();

        ActivityLogger::record('purchase_request.approved', $request, "Approved purchase request {$request->number}.", [
            'after' => ['status' => $request->status->value],
        ]);
    }

    /** Called by the approval engine when a step is rejected: back to draft with the reason. */
    public function markRejected(PurchaseRequest $request, User $approver, string $comment): void
    {
        $request = $this->lock($request);
        $this->ensureForApproval($request);
        $request->status = PurchaseRequestStatus::Draft;
        $request->rejection_comment = $comment;
        $request->save();

        ActivityLogger::record('purchase_request.rejected', $request, "Rejected purchase request {$request->number}.", [
            'after' => ['status' => $request->status->value, 'comment' => $comment],
        ]);
    }

    /**
     * Unit ids an item may be requested in: its base unit and its item conversions.
     *
     * @return list<int>
     */
    public function allowedUomIds(Item $item): array
    {
        $ids = ItemUomConversion::query()->where('item_id', $item->id)->pluck('uom_id')->all();

        return array_values(array_unique([$item->base_uom_id, ...array_map(intval(...), $ids)]));
    }

    /** @param  array<string, mixed>  $header */
    private function newDraft(array $header, PurchaseRequestSource $source, ?int $actorId): PurchaseRequest
    {
        $companyId = Company::current()->id;
        $values = $this->headerValues($header);
        $this->ensureActiveDepartment($companyId, $values['department_id']);
        $request = new PurchaseRequest($values);
        $request->company_id = $companyId;
        $request->number = $this->numberer->next('PR', $companyId, (int) now()->format('Y'));
        $request->source = $source;
        $request->status = PurchaseRequestStatus::Draft;
        $request->requested_by = $actorId;
        $request->created_by = $actorId;
        $request->updated_by = $actorId;
        $request->save();

        return $request;
    }

    /**
     * @param  array<string, mixed>  $header
     * @return array{department_id: int|null, needed_by: string|null, notes: string|null}
     */
    private function headerValues(array $header): array
    {
        $departmentId = $header['department_id'] ?? null;
        $neededBy = $header['needed_by'] ?? null;
        $notes = $header['notes'] ?? null;

        return [
            'department_id' => is_numeric($departmentId) ? (int) $departmentId : null,
            'needed_by' => is_string($neededBy) && $neededBy !== '' ? $neededBy : null,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
        ];
    }

    private function ensureActiveDepartment(int $companyId, ?int $departmentId): void
    {
        if ($departmentId === null) {
            return;
        }

        $department = Department::query()->where('company_id', $companyId)->whereKey($departmentId)->lockForUpdate()->first();
        if ($department?->status !== RecordStatus::Active) {
            throw ValidationException::withMessages(['department_id' => 'Choose an active department.']);
        }
    }

    /**
     * Make the request's lines match the given ones: lines with a known id are updated,
     * new ones added, missing ones removed (drafts only; nothing references them yet).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function syncLines(PurchaseRequest $request, array $lines, bool $keepBlankCosts = false): void
    {
        $existing = $request->lines()->get()->keyBy('id');
        $keep = [];

        foreach ($lines as $position => $input) {
            $values = $this->lineValues($input, $position);
            $id = $input['id'] ?? null;
            $line = is_numeric($id) ? $existing->get((int) $id) : null;

            if ($line === null) {
                $line = new PurchaseRequestLine;
                $line->company_id = $request->company_id;
                $line->request_id = $request->id;
            }

            if ($keepBlankCosts && $line->exists && ($values['est_unit_cost'] ?? null) === null) {
                unset($values['est_unit_cost']);
            }

            $line->fill([...$values, 'line_no' => $position + 1]);
            $line->save();
            $keep[] = $line->id;
        }

        foreach ($existing as $line) {
            if (! in_array($line->id, $keep, true)) {
                $line->delete();
            }
        }

        $request->unsetRelation('lines');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function lineValues(array $input, int $position): array
    {
        $field = fn (string $name): string => "lines.{$position}.{$name}";
        $itemId = $input['item_id'] ?? null;
        $uomId = $input['uom_id'] ?? null;
        $qty = $input['qty'] ?? null;
        $cost = $input['est_unit_cost'] ?? null;
        $item = is_numeric($itemId)
            ? Item::query()->where('company_id', Company::current()->id)->find((int) $itemId)
            : null;

        if ($item === null || ! $item->is_purchasable || $item->status !== ItemStatus::Active) {
            throw ValidationException::withMessages([$field('item_id') => 'Pick an active item that can be purchased.']);
        }

        if (! is_numeric($uomId) || ! in_array((int) $uomId, $this->allowedUomIds($item), true)) {
            throw ValidationException::withMessages([$field('uom_id') => 'Pick one of the item\'s units.']);
        }

        if (! is_numeric($qty) || BigDecimal::of((string) $qty)->isNegativeOrZero()) {
            throw ValidationException::withMessages([$field('qty') => 'Enter a quantity above zero.']);
        }

        if ($cost !== null && $cost !== '' && (! is_numeric($cost) || BigDecimal::of((string) $cost)->isNegative())) {
            throw ValidationException::withMessages([$field('est_unit_cost') => 'Enter a cost of 0 or more.']);
        }

        $neededBy = $input['needed_by'] ?? null;
        $notes = $input['notes'] ?? null;
        $sourceType = $input['source_type'] ?? null;
        $sourceId = $input['source_id'] ?? null;

        return [
            'item_id' => $item->id,
            'qty' => (string) BigDecimal::of((string) $qty)->toScale(4, RoundingMode::HalfUp),
            'uom_id' => (int) $uomId,
            'needed_by' => is_string($neededBy) && $neededBy !== '' ? $neededBy : null,
            'est_unit_cost' => $cost === null || $cost === '' ? null : (string) BigDecimal::of((string) $cost)->toScale(6, RoundingMode::HalfUp),
            'source_type' => is_string($sourceType) && $sourceType !== '' ? $sourceType : null,
            'source_id' => is_numeric($sourceId) ? (int) $sourceId : null,
            'notes' => is_string($notes) && trim($notes) !== '' ? trim($notes) : null,
        ];
    }

    private function lock(PurchaseRequest $request): PurchaseRequest
    {
        return PurchaseRequest::query()
            ->where('company_id', Company::current()->id)
            ->whereKey($request->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** The approval engine only finishes requests that are still waiting for approval. */
    private function ensureForApproval(PurchaseRequest $request): void
    {
        if ($request->status !== PurchaseRequestStatus::ForApproval) {
            throw new DocumentStateException("Purchase request {$request->number} is {$request->status->label()}, not waiting for approval.");
        }
    }

    private function ensureDraft(PurchaseRequest $request, string $message): void
    {
        if (! $request->isDraft()) {
            throw ValidationException::withMessages(['document' => $message]);
        }
    }
}
