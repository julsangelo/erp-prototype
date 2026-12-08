<?php

namespace App\Purchasing;

use App\Inventory\Enums\ItemType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\UomConverter;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\PurchasingSetting;
use App\Models\Rfq;
use App\Models\RfqLine;
use App\Models\RfqQuote;
use App\Models\RfqQuoteLine;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RfqQuoteStatus;
use App\Purchasing\Enums\RfqStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Requests for quotation: draft → sent → closed → awarded (or cancelled). Awarding one supplier's quote
 * creates a draft purchase order with the quoted prices, so normal PO approval applies.
 *
 * Payload (create, update):
 * {request_id?, reply_by?, currency?, notes?, supplier_ids: int[], lines: [{item_id, qty, uom_id?, description?, request_line_id?}]}
 */
class RfqService
{
    public const string PREFIX = 'RFQ';

    public function __construct(
        private readonly PurchasingNumberer $numberer,
        private readonly UomConverter $converter,
        private readonly PurchaseOrderService $orders,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $user, array $data): Rfq
    {
        return DB::transaction(function () use ($user, $data): Rfq {
            $built = $this->build($data);
            $companyId = Company::current()->id;

            $rfq = new Rfq;
            $rfq->company_id = $companyId;
            $rfq->number = $this->numberer->next(self::PREFIX, $companyId, now()->year);
            $rfq->status = RfqStatus::Draft;
            $rfq->created_by = $user->id;
            $rfq->updated_by = $user->id;
            $this->fill($rfq, $built);
            $rfq->save();
            $this->sync($rfq, $built);

            ActivityLogger::record('rfq.created', $rfq, "Created quotation request {$rfq->number}.", [
                'after' => ['lines' => count($built['lines']), 'suppliers' => count($built['suppliers'])],
            ]);

            return $rfq;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $data */
    public function update(Rfq $rfq, User $user, array $data): Rfq
    {
        return DB::transaction(function () use ($rfq, $user, $data): Rfq {
            $rfq = $this->lock($rfq);
            $this->assertStatus($rfq, [RfqStatus::Draft], 'Only draft quotation requests can be edited.');

            $built = $this->build($data);
            $this->fill($rfq, $built);
            $rfq->updated_by = $user->id;
            $rfq->save();
            $this->sync($rfq, $built);

            ActivityLogger::record('rfq.updated', $rfq, "Updated quotation request {$rfq->number}.");

            return $rfq;
        }, attempts: 3);
    }

    public function send(Rfq $rfq, User $user): Rfq
    {
        return DB::transaction(function () use ($rfq, $user): Rfq {
            $rfq = $this->lock($rfq);
            $this->assertStatus($rfq, [RfqStatus::Draft], 'Only draft quotation requests can be sent.');

            if (! $rfq->lines()->exists() || ! $rfq->quotes()->exists()) {
                throw new DocumentStateException('Add at least one line and one supplier before sending.');
            }

            $rfq->status = RfqStatus::Sent;
            $rfq->sent_at = now();
            $rfq->updated_by = $user->id;
            $rfq->save();

            ActivityLogger::record('rfq.sent', $rfq, "Sent quotation request {$rfq->number} to ".$rfq->quotes()->count().' suppliers.');

            return $rfq;
        }, attempts: 3);
    }

    /**
     * Record (or correct) a supplier's reply while the request is out.
     *
     * @param  array<string, mixed>  $data  {currency?, fx_rate?, lead_time_days?, payment_terms_days?, valid_until?, notes?, lines: [{rfq_line_id, unit_price?, min_qty?}]}
     */
    public function recordReply(RfqQuote $quote, User $user, array $data): RfqQuote
    {
        return DB::transaction(function () use ($quote, $user, $data): RfqQuote {
            $rfq = $this->lock($quote->rfq()->firstOrFail());
            $this->assertStatus($rfq, [RfqStatus::Sent], 'Replies can only be recorded while the request is sent.');
            $quote = RfqQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();

            if ($quote->status === RfqQuoteStatus::Declined) {
                throw new DocumentStateException('This supplier declined the request.');
            }

            $errors = [];
            [$currency, $fx] = $this->quoteCurrency($data, $rfq, $errors);
            $rows = [];
            $raw = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
            $lineIds = $rfq->lines()->pluck('id')->map(intval(...))->all();
            $priced = 0;

            foreach ($raw as $position => $row) {
                $row = is_array($row) ? $row : [];
                $lineId = is_numeric($row['rfq_line_id'] ?? null) ? (int) $row['rfq_line_id'] : 0;

                if (! in_array($lineId, $lineIds, true)) {
                    $errors["lines.{$position}.rfq_line_id"] = 'This line is not on the request.';

                    continue;
                }

                $price = $this->decimal($row['unit_price'] ?? null);
                $min = $this->decimal($row['min_qty'] ?? null);

                if ($price !== null && $price->isNegative()) {
                    $errors["lines.{$position}.unit_price"] = 'Enter a price of zero or more.';
                }

                if ($min !== null && $min->isNegative()) {
                    $errors["lines.{$position}.min_qty"] = 'The minimum qty cannot be negative.';
                }

                $priced += $price === null ? 0 : 1;
                $rows[$lineId] = [$price, $min];
            }

            if ($priced === 0 && $errors === []) {
                $errors['lines'] = 'Enter a price for at least one line.';
            }

            $lead = $this->intOrNull($data['lead_time_days'] ?? null);
            $terms = $this->intOrNull($data['payment_terms_days'] ?? null);
            $valid = $this->dateOrNull($data['valid_until'] ?? null);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $quote->currency = $currency;
            $quote->fx_rate = $fx;
            $quote->lead_time_days = $lead;
            $quote->payment_terms_days = $terms;
            $quote->valid_until = $valid === null ? null : Carbon::parse($valid);
            $quote->notes = $this->text($data['notes'] ?? null);
            $quote->status = RfqQuoteStatus::Replied;
            $quote->replied_at = now();
            $quote->save();

            foreach ($rfq->lines()->get() as $line) {
                [$price, $min] = $rows[$line->id] ?? [null, null];
                $quoteLine = RfqQuoteLine::query()->firstOrNew(['quote_id' => $quote->id, 'rfq_line_id' => $line->id]);
                $quoteLine->unit_price = $price === null ? null : (string) $price->toScale(6, RoundingMode::HalfUp);
                $quoteLine->min_qty = $min === null ? null : (string) $min->toScale(4, RoundingMode::HalfUp);
                $quoteLine->save();
            }

            ActivityLogger::record('rfq.replied', $rfq, "Recorded the reply of {$quote->supplier?->name} on {$rfq->number}.", [
                'recorded_by' => $user->id,
            ]);

            return $quote;
        }, attempts: 3);
    }

    public function decline(RfqQuote $quote, User $user): RfqQuote
    {
        return DB::transaction(function () use ($quote, $user): RfqQuote {
            $rfq = $this->lock($quote->rfq()->firstOrFail());
            $this->assertStatus($rfq, [RfqStatus::Sent], 'Replies can only be recorded while the request is sent.');
            $quote = RfqQuote::query()->whereKey($quote->id)->lockForUpdate()->firstOrFail();
            $quote->status = RfqQuoteStatus::Declined;
            $quote->replied_at = now();
            $quote->save();

            ActivityLogger::record('rfq.declined', $rfq, "{$quote->supplier?->name} declined {$rfq->number}.", ['recorded_by' => $user->id]);

            return $quote;
        }, attempts: 3);
    }

    public function close(Rfq $rfq, User $user): Rfq
    {
        return DB::transaction(function () use ($rfq, $user): Rfq {
            $rfq = $this->lock($rfq);
            $this->assertStatus($rfq, [RfqStatus::Sent], 'Only sent quotation requests can be closed.');
            $rfq->status = RfqStatus::Closed;
            $rfq->closed_at = now();
            $rfq->updated_by = $user->id;
            $rfq->save();

            ActivityLogger::record('rfq.closed', $rfq, "Closed quotation request {$rfq->number} to further replies.");

            return $rfq;
        }, attempts: 3);
    }

    /**
     * Award the whole request to one supplier's reply: a draft purchase order with the quoted unit prices,
     * currency and rate. The other replies are marked lost.
     */
    public function award(Rfq $rfq, RfqQuote $quote, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($rfq, $quote, $user): PurchaseOrder {
            $rfq = $this->lock($rfq);
            $this->assertStatus($rfq, [RfqStatus::Sent, RfqStatus::Closed], 'Only sent or closed quotation requests can be awarded.');
            $quote = RfqQuote::query()->where('rfq_id', $rfq->id)->whereKey($quote->id)->lockForUpdate()->first();

            if ($quote === null || $quote->status !== RfqQuoteStatus::Replied) {
                throw ValidationException::withMessages(['quote_id' => 'Choose a supplier that has replied.']);
            }

            if ($quote->valid_until !== null && $quote->valid_until->toDateString() < now()->toDateString()) {
                throw ValidationException::withMessages(['quote_id' => "This reply expired on {$quote->valid_until->format('d M Y')}. Ask the supplier to requote or choose another reply."]);
            }

            $quoteLines = $quote->lines()->get()->keyBy('rfq_line_id');
            $orderLines = [];

            foreach ($rfq->lines()->with('item')->get() as $line) {
                $quoted = $quoteLines->get($line->id);
                $price = $quoted?->unit_price;

                if ($quoted?->min_qty !== null && BigDecimal::of($quoted->min_qty)->isGreaterThan($line->qty)) {
                    $label = $line->item->sku ?? "#{$line->id}";
                    $minimum = Decimal::trim($quoted->min_qty);

                    throw ValidationException::withMessages(['quote_id' => "This reply needs at least {$minimum} of {$label} (minimum quantity) but the request is for ".Decimal::trim($line->qty).'. Choose another reply.']);
                }

                if ($price === null) {
                    $label = $line->item->sku ?? "#{$line->id}";

                    throw ValidationException::withMessages(['quote_id' => "This reply has no price for {$label}. Choose a reply that covers every line."]);
                }

                $orderLines[] = [
                    'request_line_id' => $line->request_line_id,
                    'line_type' => 'stock',
                    'item_id' => $line->item_id,
                    'description' => $line->description,
                    'qty' => Decimal::trim($line->qty),
                    'uom_id' => $line->uom_id,
                    'unit_price' => $price,
                ];
            }

            $order = $this->orders->createDraft($user, [
                'supplier_id' => $quote->supplier_id,
                'order_date' => now()->toDateString(),
                'currency' => $quote->currency,
                'fx_rate' => $quote->fx_rate,
                'payment_terms_days' => $quote->payment_terms_days,
                'notes' => "From quotation request {$rfq->number}.",
                'lines' => $orderLines,
            ]);
            $order->rfq_quote_id = $quote->id;
            $order->save();

            RfqQuote::query()->where('rfq_id', $rfq->id)->whereKey($quote->id)->update(['status' => RfqQuoteStatus::Awarded->value]);
            RfqQuote::query()
                ->where('rfq_id', $rfq->id)
                ->where('id', '!=', $quote->id)
                ->whereIn('status', [RfqQuoteStatus::Invited->value, RfqQuoteStatus::Replied->value])
                ->update(['status' => RfqQuoteStatus::Lost->value]);

            $rfq->status = RfqStatus::Awarded;
            $rfq->awarded_at = now();
            $rfq->awarded_quote_id = $quote->id;
            $rfq->awarded_by = $user->id;
            $rfq->updated_by = $user->id;
            $rfq->save();

            ActivityLogger::record('rfq.awarded', $rfq, "Awarded {$rfq->number} to {$quote->supplier?->name}; draft purchase order {$order->number} created.", [
                'quote_id' => $quote->id,
                'purchase_order_id' => $order->id,
            ]);

            return $order;
        }, attempts: 3);
    }

    public function cancel(Rfq $rfq, User $user, string $reason): Rfq
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for cancelling.']);
        }

        return DB::transaction(function () use ($rfq, $user, $reason): Rfq {
            $rfq = $this->lock($rfq);

            if (! $rfq->status->isCancellable()) {
                throw new DocumentStateException("A {$rfq->status->label()} quotation request cannot be cancelled.");
            }

            $before = $rfq->status;
            $rfq->status = RfqStatus::Cancelled;
            $rfq->cancel_reason = $reason;
            $rfq->cancelled_at = now();
            $rfq->cancelled_by = $user->id;
            $rfq->updated_by = $user->id;
            $rfq->save();

            ActivityLogger::record('rfq.cancelled', $rfq, "Cancelled quotation request {$rfq->number}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => RfqStatus::Cancelled->value],
                'reason' => $reason,
            ]);

            return $rfq;
        }, attempts: 3);
    }

    /**
     * The lines of an approved request that are not on a purchase order yet, as RFQ form lines.
     *
     * @return array{request: array{id: int, number: string}, lines: list<array<string, mixed>>}
     */
    public function prefill(PurchaseRequest $request): array
    {
        $request->loadMissing(['lines.item', 'lines.uom']);
        $ordered = app(PurchaseRequestConversion::class)->orderedLineIds($request->lines->pluck('id')->all());
        $lines = [];

        foreach ($request->lines as $line) {
            if (in_array($line->id, $ordered, true)) {
                continue;
            }

            $lines[] = [
                'request_line_id' => $line->id,
                'item_id' => $line->item_id,
                'description' => $line->item->name,
                'qty' => Decimal::trim($line->qty),
                'uom_id' => $line->uom_id,
            ];
        }

        return ['request' => ['id' => $request->id, 'number' => $request->number], 'lines' => $lines];
    }

    /** @param array{lines: list<array<string, mixed>>, suppliers: list<int>, request_id: int|null, reply_by: string|null, currency: string, notes: string|null} $built */
    private function fill(Rfq $rfq, array $built): void
    {
        $rfq->request_id = $built['request_id'];
        $rfq->reply_by = $built['reply_by'] === null ? null : Carbon::parse($built['reply_by']);
        $rfq->currency = $built['currency'];
        $rfq->notes = $built['notes'];
    }

    /** @param array{lines: list<array<string, mixed>>, suppliers: list<int>, request_id: int|null, reply_by: string|null, currency: string, notes: string|null} $built */
    private function sync(Rfq $rfq, array $built): void
    {
        // A draft has no replies, so its lines and invitations are simply rebuilt.
        RfqQuote::query()->where('rfq_id', $rfq->id)->delete();
        RfqLine::query()->where('rfq_id', $rfq->id)->delete();

        $lineIds = [];

        foreach ($built['lines'] as $values) {
            $line = new RfqLine;
            $line->rfq_id = $rfq->id;
            $line->item_id = $values['item_id'];
            $line->description = $values['description'];
            $line->qty = $values['qty'];
            $line->uom_id = $values['uom_id'];
            $line->request_line_id = $values['request_line_id'];
            $line->save();
            $lineIds[] = $line->id;
        }

        foreach ($built['suppliers'] as $supplierId) {
            $quote = new RfqQuote;
            $quote->rfq_id = $rfq->id;
            $quote->supplier_id = $supplierId;
            $quote->currency = $rfq->currency;
            $quote->save();

            foreach ($lineIds as $lineId) {
                $quoteLine = new RfqQuoteLine;
                $quoteLine->quote_id = $quote->id;
                $quoteLine->rfq_line_id = $lineId;
                $quoteLine->save();
            }
        }

        $rfq->unsetRelation('lines');
        $rfq->unsetRelation('quotes');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{lines: list<array<string, mixed>>, suppliers: list<int>, request_id: int|null, reply_by: string|null, currency: string, notes: string|null}
     */
    private function build(array $data): array
    {
        $errors = [];
        $companyId = Company::current()->id;
        $settings = PurchasingSetting::current();

        $requestId = $this->intOrNull($data['request_id'] ?? null);
        $request = null;

        if ($requestId !== null) {
            $request = PurchaseRequest::query()->where('company_id', $companyId)->find($requestId);

            if ($request === null || $request->status !== PurchaseRequestStatus::Approved) {
                $errors['request_id'] = 'Quotations can only be requested for an approved purchase request.';
            }
        }

        $currency = 'PHP';

        if ($settings->enabled(PurchasingFeature::MultiCurrency) && is_string($data['currency'] ?? null) && $data['currency'] !== '') {
            $currency = strtoupper($data['currency']);

            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                $errors['currency'] = 'Use a three-letter currency code, e.g. USD.';
                $currency = 'PHP';
            }
        }

        $lines = [];
        $raw = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];

        foreach ($raw as $position => $row) {
            $lines[] = $this->line(is_array($row) ? $row : [], $position, $request, $errors);
        }

        if ($lines === []) {
            $errors['lines'] = 'Add at least one line.';
        }

        $suppliers = [];
        $rawSuppliers = is_array($data['supplier_ids'] ?? null) ? array_values($data['supplier_ids']) : [];

        foreach ($rawSuppliers as $position => $value) {
            $id = $this->intOrNull($value);
            $supplier = $id === null ? null : Supplier::query()->where('company_id', $companyId)->find($id);

            if ($supplier === null || $supplier->isArchived()) {
                $errors["supplier_ids.{$position}"] = 'Choose an active supplier.';
            } elseif (in_array($supplier->id, $suppliers, true)) {
                $errors["supplier_ids.{$position}"] = 'This supplier is already invited.';
            } else {
                $suppliers[] = $supplier->id;
            }
        }

        if ($suppliers === [] && ! isset($errors['supplier_ids.0'])) {
            $errors['supplier_ids'] = 'Invite at least one supplier.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'lines' => $lines,
            'suppliers' => $suppliers,
            'request_id' => $request?->id,
            'reply_by' => $this->dateOrNull($data['reply_by'] ?? null),
            'currency' => $currency,
            'notes' => $this->text($data['notes'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function line(array $row, int $position, ?PurchaseRequest $request, array &$errors): array
    {
        $key = "lines.{$position}";
        $companyId = Company::current()->id;
        $itemId = $this->intOrNull($row['item_id'] ?? null);
        $item = $itemId === null ? null : Item::query()->where('company_id', $companyId)->find($itemId);

        if ($item === null || $item->status->value !== 'active' || ! $item->is_purchasable) {
            $errors["{$key}.item_id"] = 'Choose an active item that can be purchased.';
            $item = null;
        } elseif ($item->type !== ItemType::Stockable) {
            $errors["{$key}.item_id"] = 'Only stockable items can be requested for quotation.';
        }

        $qty = $this->decimal($row['qty'] ?? null);

        if ($qty === null || $qty->isNegativeOrZero()) {
            $errors["{$key}.qty"] = 'Enter a quantity above zero.';
        }

        $uomId = $this->intOrNull($row['uom_id'] ?? null) ?? $item?->base_uom_id;
        $uom = $uomId === null ? null : Uom::query()->where('company_id', $companyId)->find($uomId);

        if ($item !== null) {
            if ($uom === null) {
                $errors["{$key}.uom_id"] = 'Choose a unit.';
            } else {
                try {
                    $this->converter->factor($item, $uom);
                } catch (UomConversionException $exception) {
                    $errors["{$key}.uom_id"] = $exception->getMessage();
                }
            }
        }

        $requestLineId = $this->intOrNull($row['request_line_id'] ?? null);

        if ($requestLineId !== null) {
            $line = $request === null ? null : PurchaseRequestLine::query()->where('request_id', $request->id)->find($requestLineId);

            if ($line === null) {
                $errors["{$key}.request_line_id"] = 'This line is not on the purchase request.';
            } elseif ($item !== null && $line->item_id !== $item->id) {
                $errors["{$key}.item_id"] = 'This line comes from a purchase request line; keep its item.';
            }
        }

        $description = $this->text($row['description'] ?? null, 255);

        return [
            'item_id' => $item->id ?? 0,
            'description' => $description,
            'qty' => $qty === null ? '0' : (string) $qty->toScale(4, RoundingMode::HalfUp),
            'uom_id' => $uom->id ?? 0,
            'request_line_id' => $requestLineId,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $errors
     * @return array{string, string}
     */
    private function quoteCurrency(array $data, Rfq $rfq, array &$errors): array
    {
        if (! PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency)) {
            return ['PHP', '1'];
        }

        $currency = is_string($data['currency'] ?? null) && $data['currency'] !== '' ? strtoupper($data['currency']) : $rfq->currency;

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $errors['currency'] = 'Use a three-letter currency code, e.g. USD.';

            return ['PHP', '1'];
        }

        if ($currency === 'PHP') {
            return ['PHP', '1'];
        }

        $rate = $this->decimal($data['fx_rate'] ?? null);

        if ($rate === null || $rate->isNegativeOrZero()) {
            $errors['fx_rate'] = 'Enter the exchange rate to pesos.';

            return [$currency, '1'];
        }

        return [$currency, (string) $rate->toScale(6, RoundingMode::HalfUp)];
    }

    /** @param list<RfqStatus> $allowed */
    private function assertStatus(Rfq $rfq, array $allowed, string $message): void
    {
        if (! in_array($rfq->status, $allowed, true)) {
            throw new DocumentStateException($message);
        }
    }

    private function lock(Rfq $rfq): Rfq
    {
        return Rfq::query()->whereKey($rfq->id)->lockForUpdate()->firstOrFail();
    }

    private function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    private function decimal(mixed $value): ?BigDecimal
    {
        if (is_int($value) || (is_string($value) && is_numeric($value))) {
            return BigDecimal::of((string) $value);
        }

        if (is_float($value) && is_finite($value)) {
            return BigDecimal::of(rtrim(rtrim(sprintf('%.6F', $value), '0'), '.'));
        }

        return null;
    }

    private function text(mixed $value, int $max = 2000): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }

    private function dateOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value)->toDateString() : null;
    }
}
