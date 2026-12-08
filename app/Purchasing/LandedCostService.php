<?php

namespace App\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\PostingService;
use App\Inventory\Valuation\ReceiptRevaluationService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\LandedCost;
use App\Models\LandedCostAllocation;
use App\Models\LandedCostCharge;
use App\Models\LandedCostLine;
use App\Models\PurchasingSetting;
use App\Models\StockDocumentLine;
use App\Models\User;
use App\Purchasing\Enums\ChargeTreatment;
use App\Purchasing\Enums\ChargeType;
use App\Purchasing\Enums\LandedCostKind;
use App\Purchasing\Enums\LandedCostStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\SplitMethod;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Import shipments (SHP) and local landed costs (LC).
 *
 * Charges are converted to PHP (own currency and rate per charge; PHP/1 while multi-currency is off). The
 * cost-treatment charges are split over the chosen posted receipt lines by weight, value, qty or volume (4 dp,
 * the remainder lands on the last line with a basis). Posting hands that to Inventory's ReceiptRevaluationService (inventory
 * value for the on-hand share, WIP/COGS/other for the consumed share, credit accrued import costs) and books
 * import VAT as Dr input VAT / Cr accrued import costs through the purchase journal - never into inventory.
 * A posted landed cost is final: Inventory offers no reversal of a revaluation, so it cannot be undone here.
 *
 * @phpstan-type ChargeInput array{charge_type: string, supplier_id?: int|null, description?: string|null, currency?: string|null, fx_rate?: string|null, amount: string, treatment?: string|null}
 * @phpstan-type LineInput array{stock_document_line_id: int, basis_weight?: string|null, basis_volume?: string|null}
 * @phpstan-type SaveInput array{kind?: string, split_method: string, posting_date: string, reference?: string|null, notes?: string|null, lines: list<LineInput>, charges: list<ChargeInput>}
 */
class LandedCostService
{
    public const string SOURCE = 'landed_cost';

    /** Largest peso amount a decimal(18,4) column holds. */
    public const string MAX_PHP = '99999999999999.9999';

    public const string SOD_MESSAGE = 'You created this landed cost, so someone else has to post it.';

    public function __construct(
        private readonly PurchasingNumberer $numberer,
        private readonly ReceiptRevaluationService $revaluation,
        private readonly PurchaseJournal $journal,
        private readonly PostingService $posting,
    ) {}

    public function enabled(): bool
    {
        return PurchasingSetting::current()->enabled(PurchasingFeature::ImportsLandedCost);
    }

    /**
     * Posted, not reversed goods receipt lines that came from a purchase order, newest first.
     *
     * @return list<StockDocumentLine>
     */
    public function candidates(?int $orderId = null, int $limit = 400): array
    {
        $query = StockDocumentLine::query()
            ->whereNotNull('purchase_order_line_id')
            ->whereHas('document', fn ($document) => $document
                ->where('company_id', Company::current()->id)
                ->where('doc_type', DocumentType::Receipt)
                ->where('status', DocumentStatus::Posted)
                ->whereNull('reversal_of_id')
                ->whereNull('reversed_by_id'))
            ->with(['document', 'item', 'uom']);

        if ($orderId !== null) {
            $query->whereIn('purchase_order_line_id', DB::table('purchase_order_lines')->where('purchase_order_id', $orderId)->select('id'));
        }

        return array_values($query->orderByDesc('document_id')->orderBy('line_no')->limit($limit)->get()->all());
    }

    /**
     * Create a draft (kind given) or replace the lines and charges of a draft.
     *
     * @param  SaveInput  $data
     */
    public function save(?LandedCost $landedCost, User $user, array $data): LandedCost
    {
        return DB::transaction(function () use ($landedCost, $user, $data): LandedCost {
            $method = SplitMethod::from($data['split_method']);
            $companyId = Company::current()->id;

            if ($landedCost === null) {
                $kind = LandedCostKind::from($data['kind'] ?? 'import');
                $landedCost = new LandedCost;
                $landedCost->company_id = $companyId;
                $landedCost->kind = $kind;
                $landedCost->number = $this->numberer->next($kind->prefix(), $companyId, now()->year);
                $landedCost->created_by = $user->id;
                $landedCost->status = LandedCostStatus::Draft;
            } else {
                $landedCost = LandedCost::query()->whereKey($landedCost->id)->lockForUpdate()->firstOrFail();
                $this->assertDraft($landedCost);
            }

            $lines = $this->lineRows($data['lines'], $method);
            $charges = $this->chargeRows($data['charges']);

            $landedCost->split_method = $method;
            $landedCost->posting_date = CarbonImmutable::parse($data['posting_date']);
            $landedCost->reference = $this->clean($data['reference'] ?? null);
            $landedCost->notes = $this->clean($data['notes'] ?? null);
            $landedCost->total_cost = $this->sum($charges, ChargeTreatment::Cost);
            $landedCost->total_input_vat = $this->sum($charges, ChargeTreatment::InputVat);
            $landedCost->updated_by = $user->id;
            $landedCost->save();

            $landedCost->lines()->delete();
            $landedCost->charges()->delete();

            foreach ($lines as $row) {
                $landedCost->lines()->save(new LandedCostLine($row));
            }

            foreach ($charges as $row) {
                $landedCost->charges()->save(new LandedCostCharge($row));
            }

            ActivityLogger::record('landed_cost.saved', $landedCost, "Saved {$landedCost->number} as a draft.");

            return $landedCost->refresh();
        });
    }

    /**
     * The cost-treatment total split over the receipt lines by the chosen basis.
     *
     * @return array<int, string> receipt line id => amount in PHP (4 dp)
     */
    public function allocate(LandedCost $landedCost): array
    {
        $column = $landedCost->split_method->column();
        $bases = [];

        foreach ($landedCost->lines as $line) {
            $bases[$line->stock_document_line_id] = (string) ($line->getAttribute($column) ?? '0');
        }

        return self::split($bases, (string) $landedCost->total_cost);
    }

    /**
     * Split a total by weights: each share rounded to 4 dp, the last line with a positive basis takes the remainder.
     *
     * @param  array<int, string>  $bases  key => basis (qty, value, weight, volume)
     * @return array<int, string>
     */
    public static function split(array $bases, string $total): array
    {
        $sum = BigDecimal::zero();

        foreach ($bases as $basis) {
            $sum = $sum->plus($basis);
        }

        if (! $sum->isPositive()) {
            throw ValidationException::withMessages(['lines' => 'The split basis adds up to zero. Enter a basis on the lines.']);
        }

        $left = BigDecimal::of($total)->toScale(4, RoundingMode::HalfUp);
        $all = $left;
        $last = null;

        foreach ($bases as $key => $basis) {
            if (BigDecimal::of($basis)->isPositive()) {
                $last = $key;
            }
        }

        $shares = [];

        foreach ($bases as $key => $basis) {
            $share = $key === $last ? $left : $all->multipliedBy($basis)->dividedBy($sum, 4, RoundingMode::HalfUp);
            $left = $left->minus($share);
            $shares[$key] = (string) $share->toScale(4, RoundingMode::HalfUp);
        }

        return $shares;
    }

    /**
     * Where the cost would go, per receipt line (needs inventory.costs.view, checked by the caller).
     *
     * @return list<array<string, mixed>>
     */
    public function preview(LandedCost $landedCost): array
    {
        $allocations = $this->allocations($landedCost);

        return $allocations === [] ? [] : $this->revaluation->preview($allocations);
    }

    /**
     * Post to Inventory and the purchase journal in one transaction (accounting.journals.post and
     * inventory.costs.view are checked by the caller). The creator cannot post.
     *
     * @throws AuthorizationException
     */
    public function post(LandedCost $landedCost, User $user): LandedCost
    {
        return DB::transaction(function () use ($landedCost, $user): LandedCost {
            $landedCost = LandedCost::query()->whereKey($landedCost->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($landedCost, 'posted');

            if ($landedCost->created_by === $user->id) {
                throw new AuthorizationException(self::SOD_MESSAGE);
            }

            $cost = BigDecimal::of($landedCost->total_cost);
            $vat = BigDecimal::of($landedCost->total_input_vat);

            if (! $cost->isPositive() && ! $vat->isPositive()) {
                throw new DocumentStateException('There is nothing to post: add a charge.', 'charges');
            }

            $settings = PurchasingSetting::current();
            $accrued = $settings->account('accrued_import');
            $date = CarbonImmutable::parse($landedCost->posting_date->toDateString());
            $this->assertReceiptsLive($landedCost);
            // Same date rule as every Inventory posting (future date, stock freeze); a VAT-only cost never reaches the revaluation that checks it.
            $this->posting->assertPostingDate($date, $user, InventorySetting::current());
            $allocations = $this->allocations($landedCost);
            $landedCost->allocations()->delete();

            if ($allocations !== []) {
                $result = $this->revaluation->post($allocations, $accrued, self::SOURCE, $landedCost->id, $date, $user, "landed-cost-{$landedCost->id}-post");

                foreach ($result->lines as $row) {
                    $allocation = new LandedCostAllocation;
                    $allocation->landed_cost_id = $landedCost->id;
                    $allocation->stock_document_line_id = $row['line_id'];
                    $allocation->amount = $row['amount'];
                    $allocation->on_hand_share = $row['to_inventory'];
                    $allocation->consumed_share = (string) BigDecimal::of($row['to_wip'])->plus($row['to_cogs'])->plus($row['to_other'])->toScale(4, RoundingMode::HalfUp);
                    $allocation->to_wip = $row['to_wip'];
                    $allocation->to_cogs = $row['to_cogs'];
                    $allocation->to_other = $row['to_other'];
                    $allocation->old_unit_cost = $row['old_unit_cost'];
                    $allocation->new_unit_cost = $row['new_unit_cost'];
                    $allocation->save();
                }
            }

            // Import VAT is a claim on the BIR, never part of what the stock cost.
            $this->journal->record($landedCost, $date->toDateString(), $settings->account('input_vat'), $accrued, (string) $vat, "Import VAT {$landedCost->number}");

            $landedCost->status = LandedCostStatus::Posted;
            $landedCost->posted_by = $user->id;
            $landedCost->posted_at = now();
            $landedCost->save();

            ActivityLogger::record('landed_cost.posted', $landedCost, "Posted {$landedCost->number}: ₱{$cost->toScale(2, RoundingMode::HalfUp)} to stock, ₱{$vat->toScale(2, RoundingMode::HalfUp)} input VAT.");

            return $landedCost->refresh();
        });
    }

    /**
     * Source receipt lines of a draft that were reversed (or are no longer posted) after it was saved.
     *
     * @return list<string> one sentence per affected line
     */
    public function reversedLines(LandedCost $landedCost): array
    {
        $landedCost->loadMissing('lines.receiptLine.document', 'lines.receiptLine.item');
        $problems = [];

        foreach ($landedCost->lines as $line) {
            $receipt = $line->receiptLine;
            $document = $receipt?->document;

            if ($receipt === null || $document === null) {
                $problems[] = "Receipt line #{$line->stock_document_line_id} no longer exists.";

                continue;
            }

            if ($document->status !== DocumentStatus::Posted || $document->reversed_by_id !== null || $document->reversal_of_id !== null) {
                $item = $receipt->item === null ? '' : " ({$receipt->item->sku})";
                $problems[] = "Receipt {$document->number} line {$receipt->line_no}{$item} was reversed after this draft was saved.";
            }
        }

        return $problems;
    }

    private function assertReceiptsLive(LandedCost $landedCost): void
    {
        $problems = $this->reversedLines($landedCost);

        if ($problems !== []) {
            throw ValidationException::withMessages(['lines' => implode(' ', $problems).' Cancel this draft and create a new one from the current receipts.']);
        }
    }

    /** Cancel a draft. */
    public function cancel(LandedCost $landedCost, User $user, string $reason): LandedCost
    {
        return DB::transaction(function () use ($landedCost, $user, $reason): LandedCost {
            $landedCost = LandedCost::query()->whereKey($landedCost->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($landedCost, 'cancelled');

            $landedCost->status = LandedCostStatus::Cancelled;
            $landedCost->cancelled_by = $user->id;
            $landedCost->cancelled_at = now();
            $landedCost->cancel_reason = trim($reason);
            $landedCost->save();

            ActivityLogger::record('landed_cost.cancelled', $landedCost, "Cancelled {$landedCost->number}.", ['reason' => $reason]);

            return $landedCost;
        });
    }

    /** @return list<array{stock_document_line_id: int, amount: string}> */
    private function allocations(LandedCost $landedCost): array
    {
        if (! BigDecimal::of($landedCost->total_cost)->isPositive()) {
            return [];
        }

        $rows = [];

        foreach ($this->allocate($landedCost) as $lineId => $amount) {
            $rows[] = ['stock_document_line_id' => $lineId, 'amount' => $amount];
        }

        return $rows;
    }

    private function assertDraft(LandedCost $landedCost, string $verb = 'changed'): void
    {
        if ($landedCost->status !== LandedCostStatus::Draft) {
            throw new DocumentStateException("Only drafts can be {$verb}; {$landedCost->number} is {$landedCost->status->label()}.");
        }
    }

    /**
     * @param  list<LineInput>  $input
     * @return list<array<string, string|int|null>>
     */
    private function lineRows(array $input, SplitMethod $method): array
    {
        if ($input === []) {
            throw ValidationException::withMessages(['lines' => 'Choose at least one receipt line.']);
        }

        $ids = array_map(fn (array $line): int => (int) $line['stock_document_line_id'], $input);

        if (count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['lines' => 'A receipt line can only be picked once.']);
        }

        $known = [];

        foreach ($this->receiptLines($ids) as $line) {
            $known[$line->id] = $line;
        }

        $rows = [];

        foreach ($input as $index => $line) {
            $receipt = $known[(int) $line['stock_document_line_id']] ?? null;

            if ($receipt === null) {
                throw ValidationException::withMessages(["lines.{$index}.stock_document_line_id" => 'Choose a posted goods receipt line of a purchase order.']);
            }

            $weight = $this->basis($line['basis_weight'] ?? null);
            $volume = $this->basis($line['basis_volume'] ?? null);

            if (($method === SplitMethod::Weight && ! $weight?->isPositive()) || ($method === SplitMethod::Volume && ! $volume?->isPositive())) {
                throw ValidationException::withMessages(["lines.{$index}.basis_{$method->value}" => "Enter the {$method->value} of this line; the split uses it."]);
            }

            $rows[] = [
                'stock_document_line_id' => $receipt->id,
                'basis_qty' => (string) BigDecimal::of($receipt->qty_base)->toScale(4, RoundingMode::HalfUp),
                'basis_value' => (string) BigDecimal::of($receipt->qty)->multipliedBy($receipt->unit_cost ?? '0')->toScale(4, RoundingMode::HalfUp),
                'basis_weight' => $weight === null ? null : (string) $weight,
                'basis_volume' => $volume === null ? null : (string) $volume,
            ];
        }

        $column = $method->column();
        $sum = BigDecimal::zero();

        foreach ($rows as $row) {
            $sum = $sum->plus((string) $row[$column]);
        }

        if (! $sum->isPositive()) {
            throw ValidationException::withMessages(['lines' => 'The split basis adds up to zero. Pick another split or enter a basis on the lines.']);
        }

        return $rows;
    }

    /**
     * @param  list<int>  $ids
     * @return list<StockDocumentLine>
     */
    private function receiptLines(array $ids): array
    {
        return array_values(StockDocumentLine::query()
            ->whereIn('id', $ids)
            ->whereNotNull('purchase_order_line_id')
            ->whereHas('document', fn ($document) => $document
                ->where('company_id', Company::current()->id)
                ->where('doc_type', DocumentType::Receipt)
                ->where('status', DocumentStatus::Posted)
                ->whereNull('reversal_of_id')
                ->whereNull('reversed_by_id'))
            ->get()
            ->all());
    }

    private function basis(mixed $value): ?BigDecimal
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' || ! is_numeric($text) ? null : BigDecimal::of($text)->toScale(4, RoundingMode::HalfUp);
    }

    /**
     * @param  list<ChargeInput>  $input
     * @return list<array<string, string|int|null>>
     */
    private function chargeRows(array $input): array
    {
        if ($input === []) {
            throw ValidationException::withMessages(['charges' => 'Add at least one charge.']);
        }

        $multi = PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency);
        $rows = [];

        foreach ($input as $index => $charge) {
            $type = ChargeType::from($charge['charge_type']);
            $amount = BigDecimal::of($charge['amount'])->toScale(4, RoundingMode::HalfUp);
            $currency = strtoupper(trim((string) ($charge['currency'] ?? '')));
            $currency = $multi && $currency !== '' ? $currency : 'PHP';
            $rate = BigDecimal::one();

            if ($currency !== 'PHP') {
                $given = trim((string) ($charge['fx_rate'] ?? ''));

                if ($given === '' || ! is_numeric($given) || BigDecimal::of($given)->isLessThanOrEqualTo(0)) {
                    throw ValidationException::withMessages(["charges.{$index}.fx_rate" => "Enter the rate (₱ per {$currency})."]);
                }

                $rate = BigDecimal::of($given)->toScale(6, RoundingMode::HalfUp);
            }

            if (! $amount->isPositive()) {
                throw ValidationException::withMessages(["charges.{$index}.amount" => 'Enter an amount above zero.']);
            }

            $php = $amount->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp);

            if ($php->isGreaterThan(self::MAX_PHP)) {
                throw ValidationException::withMessages(["charges.{$index}.amount" => 'The amount in pesos (amount x rate) is too large. Check the amount and the rate.']);
            }

            $rows[] = [
                'charge_type' => $type->value,
                'supplier_id' => $charge['supplier_id'] ?? null,
                'description' => $this->clean($charge['description'] ?? null),
                'currency' => $currency,
                'fx_rate' => (string) $rate,
                'amount' => (string) $amount,
                'amount_php' => (string) $php,
                // VAT on importation is never cost.
                'treatment' => $type === ChargeType::ImportVat ? ChargeTreatment::InputVat->value : ChargeTreatment::from($charge['treatment'] ?? 'cost')->value,
            ];
        }

        return $rows;
    }

    /** @param  list<array<string, string|int|null>>  $charges */
    private function sum(array $charges, ChargeTreatment $treatment): string
    {
        $total = BigDecimal::zero();

        foreach ($charges as $charge) {
            if ($charge['treatment'] === $treatment->value) {
                $total = $total->plus((string) $charge['amount_php']);
            }
        }

        if ($total->isGreaterThan(self::MAX_PHP)) {
            throw ValidationException::withMessages(['charges' => 'The charges add up to too much. Check the amounts and rates.']);
        }

        return (string) $total->toScale(4, RoundingMode::HalfUp);
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
