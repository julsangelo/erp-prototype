<?php

namespace App\Inventory;

use App\Inventory\Enums\CountStatus;
use App\Inventory\Enums\CountType;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Models\Company;
use App\Models\ItemValuation;
use App\Models\Location;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockMove;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Stock count lifecycle: draft → counting (snapshot) → for approval → posted (ONE count_adjustment) | cancelled.
 *
 * The expected quantities are frozen when counting starts and are never recalculated.
 */
class StockCountService
{
    public function __construct(
        private readonly DocumentNumberer $numberer,
        private readonly DocumentService $documents,
        private readonly PostingService $posting,
    ) {}

    /**
     * @param  array{name: string, count_type: string, warehouse_id: int, location_id?: int|null, counters?: string|null}  $data
     */
    public function create(User $user, array $data): StockCount
    {
        return DB::transaction(function () use ($user, $data): StockCount {
            $company = Company::current();
            $warehouse = Warehouse::query()->where('company_id', $company->id)->find($data['warehouse_id'])
                ?? throw new StockRuleException('Choose a warehouse.', 'warehouse_id');
            $locationId = $data['location_id'] ?? null;

            if ($locationId !== null) {
                $location = Location::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->whereIn('type', [LocationType::Internal, LocationType::Subcontractor])
                    ->find($locationId);

                if ($location === null) {
                    throw new StockRuleException('Choose a location inside the warehouse.', 'location_id');
                }
            }

            $count = new StockCount([
                'name' => trim($data['name']),
                'count_type' => CountType::from($data['count_type']),
                'warehouse_id' => $warehouse->id,
                'location_id' => $locationId,
                'counters' => isset($data['counters']) && trim((string) $data['counters']) !== '' ? trim((string) $data['counters']) : null,
            ]);
            $count->company_id = $company->id;
            $count->status = CountStatus::Draft;
            $count->created_by = $user->id;
            $count->number = $this->numberer->nextForPrefix('CC', $company->id, (int) now()->year);
            $count->save();

            ActivityLogger::record('stock_count.created', $count, "Created stock count {$count->number}.");

            return $count;
        }, attempts: 3);
    }

    /** Take the snapshot of the balances in scope; the count lines are fixed from here on. */
    public function start(StockCount $count, User $user): StockCount
    {
        return DB::transaction(function () use ($count): StockCount {
            $count = $this->lock($count);

            if ($count->status !== CountStatus::Draft) {
                throw new DocumentStateException("{$count->number} is {$count->status->label()} and cannot be started.");
            }

            $locationIds = $this->scopeLocationIds($count);
            $balances = StockBalance::query()
                ->whereIn('location_id', $locationIds)
                ->where('qty_on_hand', '!=', 0)
                ->orderBy('location_id')
                ->orderBy('item_id')
                ->orderBy('lot_key')
                ->get();
            $averages = ItemValuation::query()->whereIn('item_id', $balances->pluck('item_id')->unique()->all())->pluck('average_cost', 'item_id');

            $count->snapshot_at = now();
            $count->status = CountStatus::Counting;
            $count->save();

            foreach ($balances as $balance) {
                $line = new StockCountLine([
                    'item_id' => $balance->item_id,
                    'location_id' => $balance->location_id,
                    'lot_id' => $balance->lot_id,
                    'expected_qty' => $balance->qty_on_hand,
                    'unit_cost_snapshot' => $averages[$balance->item_id] ?? '0',
                ]);
                $line->stock_count_id = $count->id;
                $line->save();
            }

            ActivityLogger::record('stock_count.started', $count, "Started {$count->number}; snapshot of {$balances->count()} lines taken.");

            return $count;
        }, attempts: 3);
    }

    /**
     * @param  list<array{id: int, counted_qty?: string|null, reason_code_id?: int|null}>  $lines
     */
    public function save(StockCount $count, User $user, array $lines): StockCount
    {
        return DB::transaction(function () use ($count, $user, $lines): StockCount {
            $count = $this->lock($count);

            if ($count->status !== CountStatus::Counting) {
                throw new DocumentStateException("{$count->number} is {$count->status->label()}; counts can only be entered while counting.");
            }

            $existing = $count->lines()->get()->keyBy('id');
            $reasons = $this->reasonIds();

            foreach ($lines as $index => $input) {
                $line = $existing->get($input['id']) ?? throw new StockRuleException('This line is not part of the count.', "lines.{$index}.id");
                $counted = $input['counted_qty'] ?? null;
                $counted = $counted === null || trim((string) $counted) === '' ? null : trim((string) $counted);
                $reasonId = $input['reason_code_id'] ?? null;

                if ($reasonId !== null && ! in_array($reasonId, $reasons, true)) {
                    throw new StockRuleException('Choose an active adjustment reason.', "lines.{$index}.reason_code_id");
                }

                if ($counted !== null && BigDecimal::of($counted)->isNegative()) {
                    throw new StockRuleException('The counted quantity cannot be negative.', "lines.{$index}.counted_qty");
                }

                $changed = ($counted === null) !== ($line->counted_qty === null)
                    || ($counted !== null && $line->counted_qty !== null && ! BigDecimal::of($counted)->isEqualTo($line->counted_qty));

                $line->counted_qty = $counted === null ? null : (string) BigDecimal::of($counted)->toScale(4, RoundingMode::HalfUp);
                $line->variance_qty = $counted === null ? null : (string) BigDecimal::of($counted)->minus($line->expected_qty)->toScale(4, RoundingMode::HalfUp);
                $line->reason_code_id = $reasonId;

                if ($changed) {
                    $line->counted_by = $counted === null ? null : $user->id;
                    $line->counted_at = $counted === null ? null : now();
                }

                $line->save();
            }

            ActivityLogger::record('stock_count.saved', $count, "Saved counts of {$count->number}.");

            return $count;
        }, attempts: 3);
    }

    public function submit(StockCount $count, User $user, bool $uncountedAsZero = false): StockCount
    {
        return DB::transaction(function () use ($count, $user, $uncountedAsZero): StockCount {
            $count = $this->lock($count);

            if ($count->status !== CountStatus::Counting) {
                throw new DocumentStateException("{$count->number} is {$count->status->label()} and cannot be submitted.");
            }

            $lines = $count->lines()->get();

            foreach ($lines->values() as $index => $line) {
                if ($line->counted_qty === null) {
                    if (! $uncountedAsZero) {
                        throw new StockRuleException('Count every line or tick "treat uncounted lines as zero".', "lines.{$index}.counted_qty");
                    }

                    $line->counted_qty = '0.0000';
                    $line->variance_qty = (string) BigDecimal::of($line->expected_qty)->negated()->toScale(4);
                    $line->counted_by = $user->id;
                    $line->counted_at = now();
                    $line->save();
                }
            }

            foreach ($lines->values() as $index => $line) {
                if (! BigDecimal::of($line->variance_qty ?? '0')->isZero() && $line->reason_code_id === null) {
                    throw new StockRuleException('Every line with a variance needs a reason code.', "lines.{$index}.reason_code_id");
                }
            }

            $count->status = CountStatus::ForApproval;
            $count->submitted_by = $user->id;
            $count->submitted_at = now();
            $count->save();

            ActivityLogger::record('stock_count.submitted', $count, "Submitted {$count->number} for approval.");

            return $count;
        }, attempts: 3);
    }

    /** @throws AuthorizationException */
    public function assertCanApprove(StockCount $count, User $user): void
    {
        $reason = $this->approvalBlock($count, $user);

        if ($reason !== null) {
            throw new AuthorizationException($reason);
        }
    }

    /** Segregation of duties: the creator, the submitter and anyone who entered counts cannot approve. */
    public function approvalBlock(StockCount $count, User $user): ?string
    {
        return match (true) {
            ! $user->hasPermission('inventory.counts.approve') => 'You do not have permission to approve stock counts.',
            $count->created_by === $user->id => 'The person who created this count cannot approve it.',
            $count->submitted_by === $user->id => 'The person who submitted this count cannot approve it.',
            $count->lines()->where('counted_by', $user->id)->exists() => 'A person who entered counts on this stock count cannot approve it.',
            default => null,
        };
    }

    /**
     * Approve and post ONE count_adjustment document: a gain or loss line per variance line, valued at the
     * item's current moving average. A count without variances is closed without a document.
     *
     * @throws AuthorizationException
     */
    public function approve(StockCount $count, User $user, string $idempotencyKey): StockCount
    {
        $this->assertCanApprove($count, $user);

        return DB::transaction(function () use ($count, $user, $idempotencyKey): StockCount {
            $count = $this->lock($count);
            $this->assertCanApprove($count, $user);

            // A double click: the same approver re-sending an approval that already went through.
            if ($count->status === CountStatus::Posted && $count->approved_by === $user->id) {
                return $count;
            }

            if ($count->status !== CountStatus::ForApproval) {
                throw new DocumentStateException("{$count->number} is {$count->status->label()} and cannot be approved.");
            }

            $lines = $count->lines()->with(['item', 'reasonCode'])->get()
                ->filter(fn (StockCountLine $line): bool => ! BigDecimal::of($line->variance_qty ?? '0')->isZero())
                ->values();

            if ($lines->isNotEmpty()) {
                $creator = User::query()->find($count->created_by) ?? $user;
                $averages = ItemValuation::query()->whereIn('item_id', $lines->pluck('item_id')->unique()->all())->pluck('average_cost', 'item_id');
                $documentLines = [];

                foreach ($lines as $line) {
                    $variance = BigDecimal::of($line->variance_qty ?? '0');
                    $gain = $variance->isPositive();
                    $documentLines[] = [
                        'item_id' => $line->item_id,
                        'qty' => (string) $variance->abs()->strippedOfTrailingZeros(),
                        'uom_id' => (int) $line->item?->base_uom_id,
                        'direction' => $gain ? 'gain' : 'loss',
                        'from_location_id' => $gain ? null : $line->location_id,
                        'to_location_id' => $gain ? $line->location_id : null,
                        'lot_id' => $line->lot_id,
                        'unit_cost' => $gain ? (string) BigDecimal::of($averages[$line->item_id] ?? '0')->strippedOfTrailingZeros() : null,
                        'notes' => $line->reasonCode !== null ? "{$line->reasonCode->code} · {$line->reasonCode->name}" : null,
                    ];
                }

                $document = $this->documents->createDraft($creator, DocumentType::CountAdjustment, [
                    'posting_date' => now()->toDateString(),
                    'reference' => $count->number,
                    'reason_code_id' => ReasonCode::query()->where('company_id', $count->company_id)->where('code', 'CNT')->value('id'),
                    'notes' => "Variances of stock count {$count->number}.",
                    'lines' => $documentLines,
                ], $count);
                $document->status = DocumentStatus::ForApproval;
                $document->submitted_by = $count->submitted_by;
                $document->submitted_at = $count->submitted_at;
                $document->save();

                $document = $this->posting->approve($document, $user, $idempotencyKey);
                $count->adjustment_document_id = $document->id;
            }

            $count->status = CountStatus::Posted;
            $count->approved_by = $user->id;
            $count->approved_at = now();
            $count->save();

            ActivityLogger::record('stock_count.approved', $count, "Approved {$count->number}.");

            return $count;
        }, attempts: 3);
    }

    /** @throws AuthorizationException */
    public function reject(StockCount $count, User $user, ?string $comment): StockCount
    {
        $this->assertCanApprove($count, $user);

        return DB::transaction(function () use ($count, $comment): StockCount {
            $count = $this->lock($count);

            if ($count->status !== CountStatus::ForApproval) {
                throw new DocumentStateException("{$count->number} is {$count->status->label()} and cannot be rejected.");
            }

            $count->status = CountStatus::Counting;
            $count->submitted_by = null;
            $count->submitted_at = null;
            $count->save();

            ActivityLogger::record('stock_count.rejected', $count, "Sent {$count->number} back to counting.", ['comment' => $comment]);

            return $count;
        }, attempts: 3);
    }

    public function cancel(StockCount $count, User $user): StockCount
    {
        return DB::transaction(function () use ($count): StockCount {
            $count = $this->lock($count);

            if (in_array($count->status, [CountStatus::Posted, CountStatus::Cancelled], true)) {
                throw new DocumentStateException("{$count->number} is {$count->status->label()} and cannot be cancelled.");
            }

            $count->status = CountStatus::Cancelled;
            $count->save();

            ActivityLogger::record('stock_count.cancelled', $count, "Cancelled {$count->number}.");

            return $count;
        }, attempts: 3);
    }

    /**
     * Net posted moves per line after the snapshot (informational; never changes the expected quantity).
     *
     * @return array<int, BigDecimal> keyed by count line id
     */
    public function movesSinceSnapshot(StockCount $count): array
    {
        $result = [];

        if ($count->snapshot_at === null) {
            return $result;
        }

        $lines = $count->lines()->get();
        $locationIds = $lines->pluck('location_id')->unique()->all();
        $moves = StockMove::query()
            ->where('created_at', '>', $count->snapshot_at)
            ->whereIn('item_id', $lines->pluck('item_id')->unique()->all())
            ->where(fn ($query) => $query->whereIn('from_location_id', $locationIds)->orWhereIn('to_location_id', $locationIds))
            ->get(['item_id', 'lot_id', 'from_location_id', 'to_location_id', 'qty_base']);

        foreach ($lines as $line) {
            $net = BigDecimal::zero();

            foreach ($moves as $move) {
                if ($move->item_id !== $line->item_id || $move->lot_id !== $line->lot_id) {
                    continue;
                }

                if ($move->to_location_id === $line->location_id) {
                    $net = $net->plus($move->qty_base);
                }

                if ($move->from_location_id === $line->location_id) {
                    $net = $net->minus($move->qty_base);
                }
            }

            $result[$line->id] = $net;
        }

        return $result;
    }

    /**
     * Internal and subcontractor locations in the count's scope (the chosen location and its children). A count of
     * the whole warehouse includes the subcontractor locations placed under it; a count can also scope one of them.
     *
     * @return list<int>
     */
    public function scopeLocationIds(StockCount $count): array
    {
        $locations = Location::query()
            ->where('warehouse_id', $count->warehouse_id)
            ->whereIn('type', [LocationType::Internal, LocationType::Subcontractor])
            ->get(['id', 'parent_id']);

        if ($count->location_id === null) {
            return array_values($locations->map(fn (Location $location): int => $location->id)->all());
        }

        $scope = [$count->location_id];
        $added = true;

        while ($added) {
            $added = false;

            foreach ($locations as $location) {
                if ($location->parent_id !== null && in_array($location->parent_id, $scope, true) && ! in_array($location->id, $scope, true)) {
                    $scope[] = $location->id;
                    $added = true;
                }
            }
        }

        return $scope;
    }

    /** @return list<int> */
    public function reasonIds(): array
    {
        return array_values(ReasonCode::query()
            ->where('company_id', Company::current()->id)
            ->where('status', RecordStatus::Active)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all());
    }

    private function lock(StockCount $count): StockCount
    {
        return StockCount::query()->whereKey($count->id)->lockForUpdate()->firstOrFail();
    }
}
