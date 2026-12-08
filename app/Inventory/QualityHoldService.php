<?php

namespace App\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Location;
use App\Models\Lot;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quality hold: lots in quarantine, their QC test results, and the release / partial release / reject decision.
 * Release = internal transfer out of the quarantine location + lot released. Reject = QCR scrap + lot rejected.
 */
class QualityHoldService
{
    public const array DECISIONS = ['release_all', 'partial', 'reject'];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly PostingService $posting,
    ) {}

    /**
     * Lots on hold: quarantine status, or stock in a quarantine location.
     *
     * @return Builder<Lot>
     */
    public function heldLots(): Builder
    {
        return Lot::query()
            ->where('company_id', Company::current()->id)
            ->where(fn (Builder $query) => $query
                ->where('qc_status', LotStatus::Quarantine)
                ->orWhereIn('id', StockBalance::query()
                    ->select('lot_id')
                    ->whereNotNull('lot_id')
                    ->where('qty_on_hand', '>', 0)
                    ->whereHas('location', fn (Builder $location) => $location->where('is_quarantine', true))));
    }

    /**
     * @param  list<array{test: string, spec?: string|null, result?: string|null, status: string}>  $tests
     */
    public function saveTests(Lot $lot, array $tests): Lot
    {
        $clean = [];

        foreach ($tests as $index => $test) {
            if (! in_array($test['status'], ['pass', 'fail', 'pending'], true)) {
                throw new StockRuleException('Choose pass, fail or pending.', "tests.{$index}.status");
            }

            $clean[] = [
                'test' => trim($test['test']),
                'spec' => isset($test['spec']) ? trim((string) $test['spec']) : null,
                'result' => isset($test['result']) ? trim((string) $test['result']) : null,
                'status' => $test['status'],
            ];
        }

        $lot->qc_tests = $clean;
        $lot->save();

        ActivityLogger::record('lot.qc_tests_saved', $lot, "Saved QC results of lot {$lot->lot_no}.");

        return $lot;
    }

    /**
     * @return StockDocument|null the transfer or scrap document (null when nothing had to move)
     */
    public function decide(Lot $lot, User $user, string $decision, ?string $qty, ?int $toLocationId, string $idempotencyKey): ?StockDocument
    {
        if (! in_array($decision, self::DECISIONS, true)) {
            throw new StockRuleException('Choose release, partial release or reject.', 'decision');
        }

        return DB::transaction(function () use ($lot, $user, $decision, $qty, $toLocationId, $idempotencyKey): ?StockDocument {
            $lot = Lot::query()->with('item')->whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if ($decision !== 'reject' && $lot->hasPendingTests()) {
                throw new DocumentStateException('Release is blocked while a QC test is pending.', 'decision');
            }

            $balances = StockBalance::query()
                ->with('location')
                ->where('lot_id', $lot->id)
                ->where('qty_on_hand', '>', 0)
                ->orderBy('location_id')
                ->get()
                ->filter(fn (StockBalance $balance): bool => $balance->location?->type === LocationType::Internal)
                ->values();

            $document = $decision === 'reject'
                ? $this->reject($lot, $user, $balances, $idempotencyKey)
                : $this->release($lot, $user, $balances, $decision === 'partial' ? $qty : null, $toLocationId, $idempotencyKey);

            return $document;
        }, attempts: 3);
    }

    /**
     * @param  Collection<int, StockBalance>  $balances
     */
    private function release(Lot $lot, User $user, Collection $balances, ?string $qty, ?int $toLocationId, string $key): ?StockDocument
    {
        $target = $toLocationId === null ? null : Location::query()
            ->where('company_id', $lot->company_id)
            ->where('type', LocationType::Internal)
            ->where('is_quarantine', false)
            ->find($toLocationId);

        $quarantined = $balances->filter(fn (StockBalance $balance): bool => $balance->location?->is_quarantine === true)->values();
        $available = $quarantined->reduce(fn (BigDecimal $sum, StockBalance $balance): BigDecimal => $sum->plus($balance->qty_on_hand), BigDecimal::zero());

        if ($qty !== null) {
            $wanted = BigDecimal::of($qty);

            if ($quarantined->isEmpty()) {
                throw new StockRuleException('Partial release needs the stock in a quarantine location.', 'qty');
            }

            if ($wanted->isNegativeOrZero() || $wanted->isGreaterThan($available)) {
                throw new StockRuleException('Enter a quantity between 0 and '.Format::raw($available).'.', 'qty');
            }
        } else {
            $wanted = $available;
        }

        $document = null;

        if ($wanted->isPositive()) {
            if ($target === null) {
                throw new StockRuleException('Choose the location to release to.', 'to_location_id');
            }

            $lines = [];
            $left = $wanted;

            foreach ($quarantined as $balance) {
                if ($left->isNegativeOrZero()) {
                    break;
                }

                $take = BigDecimal::of($balance->qty_on_hand)->isLessThan($left) ? BigDecimal::of($balance->qty_on_hand) : $left;
                $left = $left->minus($take);
                $lines[] = [
                    'item_id' => $lot->item_id,
                    'qty' => (string) $take->strippedOfTrailingZeros(),
                    'uom_id' => (int) $lot->item?->base_uom_id,
                    'from_location_id' => $balance->location_id,
                    'to_location_id' => $target->id,
                    'lot_id' => $lot->id,
                ];
            }

            $document = $this->documents->createDraft($user, DocumentType::Transfer, [
                'posting_date' => now()->toDateString(),
                'reference' => "QC release {$lot->lot_no}",
                'notes' => "Quality release of lot {$lot->lot_no}.",
                'lines' => $lines,
            ]);
            $document = $this->posting->post($document, $user, $key);
        }

        $lot->qc_status = LotStatus::Released;
        $lot->save();

        ActivityLogger::record('lot.released', $lot, "Released lot {$lot->lot_no}".($document !== null ? " with {$document->number}." : '.'));

        return $document;
    }

    /**
     * @param  Collection<int, StockBalance>  $balances
     */
    private function reject(Lot $lot, User $user, Collection $balances, string $key): ?StockDocument
    {
        $document = null;

        if ($balances->isNotEmpty()) {
            $document = $this->documents->createDraft($user, DocumentType::Scrap, [
                'posting_date' => now()->toDateString(),
                'reference' => "QC reject {$lot->lot_no}",
                'reason_code_id' => ReasonCode::query()->where('company_id', $lot->company_id)->where('code', 'QCR')->value('id'),
                'notes' => "QC reject of lot {$lot->lot_no}.",
                'lines' => array_values($balances->map(fn (StockBalance $balance): array => [
                    'item_id' => $lot->item_id,
                    'qty' => (string) BigDecimal::of($balance->qty_on_hand)->strippedOfTrailingZeros(),
                    'uom_id' => (int) $lot->item?->base_uom_id,
                    'from_location_id' => $balance->location_id,
                    'lot_id' => $lot->id,
                ])->all()),
            ]);

            $document = DocumentType::Scrap->needsApproval(InventorySetting::current())
                ? $this->documents->submit($document, $user)
                : $this->posting->post($document, $user, $key);
        }

        $lot->qc_status = LotStatus::Rejected;
        $lot->save();

        ActivityLogger::record('lot.rejected', $lot, "Rejected lot {$lot->lot_no}".($document !== null ? "; scrap {$document->number}." : '.'));

        return $document;
    }
}
