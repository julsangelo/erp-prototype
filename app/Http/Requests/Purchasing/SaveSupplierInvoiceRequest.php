<?php

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Header + lines of a supplier invoice. Rules that need the PO lines (supplier, currency, status,
 * duplicate supplier invoice numbers) run in SupplierInvoiceService.
 */
class SaveSupplierInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('purchasing.orders.create');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'supplier_invoice_no' => ['required', 'string', 'max:60'],
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:invoice_date'],
            'fx_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999', 'decimal:0,6'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'action' => ['nullable', 'in:draft,match'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*' => ['array'],
            'lines.*.purchase_order_line_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'min:0', 'max:99999999999999', 'decimal:0,4'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,6'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'supplier_invoice_no.required' => 'Enter the supplier\'s invoice number.',
            'invoice_date.required' => 'Enter the invoice date.',
            'due_date.after_or_equal' => 'The due date cannot be before the invoice date.',
            'lines.required' => 'Add at least one purchase order line.',
            'lines.min' => 'Add at least one purchase order line.',
            'lines.*.qty.required' => 'Enter the billed quantity (0 to leave the line off).',
            'lines.*.qty.decimal' => 'Use at most 4 decimals.',
            'lines.*.unit_price.required' => 'Enter the billed unit price.',
            'lines.*.unit_price.decimal' => 'Use at most 6 decimals.',
        ];
    }

    /** @return array<string, mixed> */
    public function invoiceData(): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->safe()->except('action');

        return $data;
    }

    /** Save and run matching, or keep as draft. */
    public function wantsMatch(): bool
    {
        return $this->input('action', 'match') === 'match';
    }
}
