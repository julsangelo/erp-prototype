<?php

namespace App\Http\Requests\Purchasing;

use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\VatType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Header + lines of a purchase order draft or amendment. Rules that need the database or the
 * purchasing settings (supplier, items, units, feature toggles) run in PurchaseOrderService.
 */
class SavePurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('purchasing.orders.create');
    }

    /** @return array<string, list<string|Enum>> */
    public function rules(): array
    {
        $amending = $this->routeIs('purchasing.orders.amend');

        return [
            'supplier_id' => $amending ? ['nullable', 'integer'] : ['required', 'integer'],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'expected_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
            'department_id' => ['nullable', 'integer'],
            'ship_to_location_id' => ['nullable', 'integer'],
            'currency' => ['nullable', 'string', 'size:3'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999', 'decimal:0,6'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_dropship' => ['nullable', 'boolean'],
            'dropship_customer_name' => ['nullable', 'string', 'max:150'],
            'dropship_contact' => ['nullable', 'string', 'max:150'],
            'dropship_phone' => ['nullable', 'string', 'max:50'],
            'dropship_address' => ['nullable', 'string', 'max:1000'],
            'dropship_customer_ref' => ['nullable', 'string', 'max:100'],
            'change_note' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*' => ['array'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.request_line_id' => ['nullable', 'integer'],
            'lines.*.agreement_line_id' => ['nullable', 'integer'],
            'lines.*.line_type' => ['required', Rule::enum(LineType::class)],
            'lines.*.item_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.expense_account' => ['nullable', 'string', 'max:100'],
            'lines.*.asset_class' => ['nullable', 'string', 'max:100'],
            'lines.*.bom_id' => ['nullable', 'integer'],
            'lines.*.deliver_to_location_id' => ['nullable', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999999999', 'decimal:0,4'],
            'lines.*.uom_id' => ['nullable', 'integer'],
            'lines.*.uom_label' => ['nullable', 'string', 'max:20'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,6'],
            'lines.*.vat_type' => ['nullable', Rule::enum(VatType::class)],
            'lines.*.ewt_atc' => ['nullable', 'string', 'max:10'],
            'lines.*.expected_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'supplier_id.required' => 'Choose a supplier.',
            'order_date.required' => 'Enter the order date.',
            'expected_date.after_or_equal' => 'The expected date cannot be before the order date.',
            'lines.required' => 'Add at least one line.',
            'lines.min' => 'Add at least one line.',
            'lines.max' => 'A purchase order can have at most 200 lines.',
            'lines.*.line_type.required' => 'Choose a line type.',
            'lines.*.qty.required' => 'Enter a quantity.',
            'lines.*.qty.gt' => 'Enter a quantity above zero.',
            'lines.*.qty.decimal' => 'Use at most 4 decimals.',
            'lines.*.unit_price.required' => 'Enter a unit price.',
            'lines.*.unit_price.decimal' => 'Use at most 6 decimals.',
        ];
    }

    /** @return array<string, mixed> */
    public function orderData(): array
    {
        $data = $this->validated();
        unset($data['change_note']);

        return $data;
    }
}
