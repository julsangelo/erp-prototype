<?php

namespace App\Purchasing;

use App\Inventory\Enums\ItemType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\UomConverter;
use App\Models\BlanketAgreement;
use App\Models\BlanketAgreementLine;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\BlanketAgreementStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Blanket agreements: draft → active → closed. Only drafts are edited; once active, the lines (price,
 * quantities) are fixed and call-offs draw on them through purchase order lines.
 *
 * Payload: {supplier_id, valid_from, valid_to, currency?, notes?,
 *  lines: [{item_id, uom_id?, qty_agreed, unit_price, min_call_off_qty?, overrun_pct?}]}
 */
class BlanketAgreementService
{
    public const string PREFIX = 'BA';

    public function __construct(
        private readonly PurchasingNumberer $numberer,
        private readonly UomConverter $converter,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $user, array $data): BlanketAgreement
    {
        return DB::transaction(function () use ($user, $data): BlanketAgreement {
            $built = $this->build($data);
            $companyId = Company::current()->id;

            $agreement = new BlanketAgreement;
            $agreement->company_id = $companyId;
            $agreement->number = $this->numberer->next(self::PREFIX, $companyId, now()->year);
            $agreement->status = BlanketAgreementStatus::Draft;
            $agreement->created_by = $user->id;
            $agreement->updated_by = $user->id;
            $this->fill($agreement, $built);
            $agreement->save();
            $this->sync($agreement, $built['lines']);

            ActivityLogger::record('blanket_agreement.created', $agreement, "Created blanket agreement {$agreement->number}.", [
                'after' => ['lines' => count($built['lines'])],
            ]);

            return $agreement;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $data */
    public function update(BlanketAgreement $agreement, User $user, array $data): BlanketAgreement
    {
        return DB::transaction(function () use ($agreement, $user, $data): BlanketAgreement {
            $agreement = $this->lock($agreement);

            if ($agreement->status !== BlanketAgreementStatus::Draft) {
                throw new DocumentStateException('Only draft agreements can be edited.');
            }

            $built = $this->build($data);
            $this->fill($agreement, $built);
            $agreement->updated_by = $user->id;
            $agreement->save();
            $this->sync($agreement, $built['lines']);

            ActivityLogger::record('blanket_agreement.updated', $agreement, "Updated blanket agreement {$agreement->number}.");

            return $agreement;
        }, attempts: 3);
    }

    public function activate(BlanketAgreement $agreement, User $user): BlanketAgreement
    {
        return DB::transaction(function () use ($agreement, $user): BlanketAgreement {
            $agreement = $this->lock($agreement);

            if ($agreement->status !== BlanketAgreementStatus::Draft) {
                throw new DocumentStateException('Only draft agreements can be activated.');
            }

            if (! $agreement->lines()->exists()) {
                throw new DocumentStateException('Add at least one line before activating.');
            }

            if ($agreement->supplier?->isArchived()) {
                throw new DocumentStateException('This supplier is archived.');
            }

            $agreement->status = BlanketAgreementStatus::Active;
            $agreement->activated_by = $user->id;
            $agreement->activated_at = now();
            $agreement->updated_by = $user->id;
            $agreement->save();

            ActivityLogger::record('blanket_agreement.activated', $agreement, "Activated blanket agreement {$agreement->number}.", [
                'before' => ['status' => BlanketAgreementStatus::Draft->value],
                'after' => ['status' => BlanketAgreementStatus::Active->value],
            ]);

            return $agreement;
        }, attempts: 3);
    }

    public function close(BlanketAgreement $agreement, User $user, string $reason): BlanketAgreement
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for closing.']);
        }

        return DB::transaction(function () use ($agreement, $user, $reason): BlanketAgreement {
            $agreement = $this->lock($agreement);

            if ($agreement->status !== BlanketAgreementStatus::Active) {
                throw new DocumentStateException('Only active agreements can be closed.');
            }

            $agreement->status = BlanketAgreementStatus::Closed;
            $agreement->closed_by = $user->id;
            $agreement->closed_at = now();
            $agreement->close_reason = $reason;
            $agreement->updated_by = $user->id;
            $agreement->save();

            ActivityLogger::record('blanket_agreement.closed', $agreement, "Closed blanket agreement {$agreement->number}.", [
                'before' => ['status' => BlanketAgreementStatus::Active->value],
                'after' => ['status' => BlanketAgreementStatus::Closed->value],
                'reason' => $reason,
            ]);

            return $agreement;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $built */
    private function fill(BlanketAgreement $agreement, array $built): void
    {
        $agreement->supplier_id = $built['supplier_id'];
        $agreement->valid_from = $built['valid_from'];
        $agreement->valid_to = $built['valid_to'];
        $agreement->currency = $built['currency'];
        $agreement->notes = $built['notes'];
    }

    /** @param list<array<string, mixed>> $lines */
    private function sync(BlanketAgreement $agreement, array $lines): void
    {
        BlanketAgreementLine::query()->where('agreement_id', $agreement->id)->delete();

        foreach ($lines as $values) {
            $line = new BlanketAgreementLine;
            $line->agreement_id = $agreement->id;
            $line->item_id = $values['item_id'];
            $line->uom_id = $values['uom_id'];
            $line->qty_agreed = $values['qty_agreed'];
            $line->unit_price = $values['unit_price'];
            $line->min_call_off_qty = $values['min_call_off_qty'];
            $line->overrun_pct = $values['overrun_pct'];
            $line->save();
        }

        $agreement->unsetRelation('lines');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function build(array $data): array
    {
        $errors = [];
        $companyId = Company::current()->id;
        $supplierId = $this->intOrNull($data['supplier_id'] ?? null);
        $supplier = $supplierId === null ? null : Supplier::query()->where('company_id', $companyId)->find($supplierId);

        if ($supplier === null || $supplier->isArchived()) {
            $errors['supplier_id'] = 'Choose an active supplier.';
        }

        $from = $this->dateOrNull($data['valid_from'] ?? null);
        $to = $this->dateOrNull($data['valid_to'] ?? null);

        if ($from === null) {
            $errors['valid_from'] = 'Enter the first day of the agreement.';
        }

        if ($to === null) {
            $errors['valid_to'] = 'Enter the last day of the agreement.';
        } elseif ($from !== null && $to < $from) {
            $errors['valid_to'] = 'The agreement cannot end before it starts.';
        }

        $currency = 'PHP';

        if (PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency) && is_string($data['currency'] ?? null) && $data['currency'] !== '') {
            $currency = strtoupper($data['currency']);

            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                $errors['currency'] = 'Use a three-letter currency code, e.g. USD.';
                $currency = 'PHP';
            }
        }

        $lines = [];
        $raw = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
        $seen = [];

        foreach ($raw as $position => $row) {
            $line = $this->line(is_array($row) ? $row : [], $position, $errors);
            $pair = $line['item_id'].':'.$line['uom_id'];

            if ($line['item_id'] !== 0 && isset($seen[$pair])) {
                $errors["lines.{$position}.item_id"] = 'This item and unit is already on the agreement.';
            }

            $seen[$pair] = true;
            $lines[] = $line;
        }

        if ($lines === []) {
            $errors['lines'] = 'Add at least one line.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'supplier_id' => $supplier?->id,
            'valid_from' => $from,
            'valid_to' => $to,
            'currency' => $currency,
            'notes' => is_string($data['notes'] ?? null) && trim($data['notes']) !== '' ? mb_substr(trim($data['notes']), 0, 2000) : null,
            'lines' => $lines,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function line(array $row, int $position, array &$errors): array
    {
        $key = "lines.{$position}";
        $companyId = Company::current()->id;
        $itemId = $this->intOrNull($row['item_id'] ?? null);
        $item = $itemId === null ? null : Item::query()->where('company_id', $companyId)->find($itemId);

        if ($item === null || $item->status->value !== 'active' || ! $item->is_purchasable) {
            $errors["{$key}.item_id"] = 'Choose an active item that can be purchased.';
            $item = null;
        } elseif ($item->type !== ItemType::Stockable) {
            $errors["{$key}.item_id"] = 'Only stockable items can be on an agreement.';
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

        $qty = $this->decimal($row['qty_agreed'] ?? null);

        if ($qty === null || $qty->isNegativeOrZero()) {
            $errors["{$key}.qty_agreed"] = 'Enter an agreed quantity above zero.';
        }

        $price = $this->decimal($row['unit_price'] ?? null);

        if ($price === null || $price->isNegative()) {
            $errors["{$key}.unit_price"] = 'Enter a unit price of zero or more.';
        }

        $min = $this->decimal($row['min_call_off_qty'] ?? null);

        if ($min !== null && $min->isNegative()) {
            $errors["{$key}.min_call_off_qty"] = 'The minimum call-off cannot be negative.';
        }

        $overrun = $this->decimal($row['overrun_pct'] ?? null) ?? BigDecimal::zero();

        if ($overrun->isNegative() || $overrun->isGreaterThan(100)) {
            $errors["{$key}.overrun_pct"] = 'The over-run must be between 0 and 100%.';
        }

        return [
            'item_id' => $item->id ?? 0,
            'uom_id' => $uom->id ?? 0,
            'qty_agreed' => $qty === null ? '0' : (string) $qty->toScale(4, RoundingMode::HalfUp),
            'unit_price' => $price === null ? '0' : (string) $price->toScale(6, RoundingMode::HalfUp),
            'min_call_off_qty' => $min === null || $min->isZero() ? null : (string) $min->toScale(4, RoundingMode::HalfUp),
            'overrun_pct' => (string) $overrun->toScale(4, RoundingMode::HalfUp),
        ];
    }

    private function lock(BlanketAgreement $agreement): BlanketAgreement
    {
        return BlanketAgreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();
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

    private function dateOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value)->toDateString() : null;
    }
}
