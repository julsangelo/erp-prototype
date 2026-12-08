<?php

namespace App\Http\Requests\Purchasing;

use App\Inventory\Enums\RecordStatus as ItemStatus;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchasingSetting;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\PurchaseRequestService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

class SaveSupplierPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('purchasing.suppliers.manage');
    }

    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (['supplier_sku', 'currency'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = trim($value);
                $trimmed[$field] = $value === '' ? null : ($field === 'currency' ? strtoupper($value) : $value);
            }
        }

        $this->merge($trimmed);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'item_id' => ['required', 'integer'],
            'supplier_sku' => ['nullable', 'string', 'max:60'],
            'uom_id' => ['required', 'integer'],
            'min_qty' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:999999999999'],
            'unit_price' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:999999999999'],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['item_id', 'uom_id'])) {
                    return;
                }

                $item = Item::query()->where('company_id', Company::current()->id)->find($this->integer('item_id'));

                if ($item === null || ! $item->is_purchasable || $item->status !== ItemStatus::Active) {
                    $validator->errors()->add('item_id', 'Pick an active item that can be purchased.');

                    return;
                }

                if (! in_array($this->integer('uom_id'), app(PurchaseRequestService::class)->allowedUomIds($item), true)) {
                    $validator->errors()->add('uom_id', 'Pick one of the item\'s units.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'item_id.*' => 'Pick an item.',
            'uom_id.*' => 'Pick a unit.',
            'min_qty.*' => 'Enter a minimum quantity of 0 or more.',
            'unit_price.*' => 'Enter a price of 0 or more (up to 6 decimals).',
            'currency.regex' => 'Use a 3-letter currency code, e.g. PHP or USD.',
            'valid_from.*' => 'Enter the date the price starts.',
            'valid_to.*' => 'Enter an end date on or after the start date, or leave it empty.',
            'lead_time_days.*' => 'Enter lead time in days (0 to 365).',
        ];
    }

    /**
     * Validated attributes ready to fill; the currency is PHP while multi-currency is switched off.
     *
     * @return array<string, mixed>
     */
    public function priceAttributes(): array
    {
        $data = $this->validated();
        $currency = $data['currency'] ?? null;
        $data['currency'] = PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency) && is_string($currency)
            ? $currency
            : 'PHP';
        $data['min_qty'] = $data['min_qty'] ?? '0';

        foreach (['supplier_sku', 'valid_to', 'lead_time_days'] as $optional) {
            $data[$optional] ??= null;
        }

        return $data;
    }
}
