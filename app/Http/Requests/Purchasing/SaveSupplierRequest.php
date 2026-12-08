<?php

namespace App\Http\Requests\Purchasing;

use App\Models\Company;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\VatStatus;
use App\Purchasing\EwtCode;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Validator;

class SaveSupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('purchasing.suppliers.manage');
    }

    protected function prepareForValidation(): void
    {
        $trimmed = [];

        foreach (['code', 'name', 'trade_name', 'tin', 'address', 'city', 'contact_person', 'email', 'phone', 'notes', 'currency'] as $field) {
            $value = $this->input($field);

            if (is_string($value)) {
                $value = trim($value);
                $trimmed[$field] = $value === '' ? null : $value;
            }
        }

        foreach (['code', 'currency'] as $field) {
            if (isset($trimmed[$field])) {
                $trimmed[$field] = strtoupper($trimmed[$field]);
            }
        }

        $this->merge($trimmed);
    }

    /** @return array<string, list<string|Enum|In|Unique>> */
    public function rules(): array
    {
        $supplier = $this->route('supplier');

        return [
            'code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('suppliers', 'code')
                    ->where('company_id', Company::current()->id)
                    ->ignore($supplier instanceof Supplier ? $supplier->id : null),
            ],
            'name' => ['required', 'string', 'max:255'],
            'trade_name' => ['nullable', 'string', 'max:255'],
            'tin' => ['nullable', 'string', 'regex:'.Supplier::TIN_PATTERN],
            'vat_status' => ['required', Rule::enum(VatStatus::class)],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:254', 'email'],
            'phone' => ['nullable', 'string', 'max:50'],
            'default_ewt_atc' => ['nullable', 'string', Rule::in(EwtCode::codes())],
            'default_ewt_rate' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'service_ewt_atc' => ['nullable', 'string', Rule::in(EwtCode::codes())],
            'service_ewt_rate' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:365'],
            'currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'match_mode' => ['required', Rule::enum(MatchMode::class)],
            'qty_tolerance_pct' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'price_tolerance_pct' => ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'max:100'],
            'price_tolerance_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'default_line_type' => ['required', Rule::enum(LineType::class)->except(LineType::Subcontract)],
            'is_subcontractor' => ['nullable', 'boolean'],
            'is_preferred' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->boolean('is_subcontractor') && ! PurchasingSetting::current()->enabled(PurchasingFeature::Subcontracting)
                    && ! ($this->route('supplier') instanceof Supplier && $this->route('supplier')->is_subcontractor)) {
                    $validator->errors()->add('is_subcontractor', 'Subcontracting is switched off in Purchasing settings.');
                }

                if ($validator->errors()->has('default_line_type')) {
                    return;
                }

                if ($this->input('default_line_type') === LineType::Stock->value
                    && ! PurchasingSetting::current()->enabled(PurchasingFeature::StockLines)) {
                    $validator->errors()->add('default_line_type', 'Stock lines are switched off in Purchasing settings.');
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.required' => 'Enter a supplier code.',
            'code.max' => 'Use a code with 20 characters or fewer.',
            'code.regex' => 'Use letters, numbers and dashes only.',
            'code.unique' => 'Another supplier already uses this code.',
            'name.required' => 'Enter the supplier name.',
            'name.max' => 'Use a name with 255 characters or fewer.',
            'tin.regex' => 'Enter the TIN as 000-000-000-00000.',
            'vat_status.*' => 'Select VAT registered or non-VAT.',
            'email.email' => 'Enter a valid email address.',
            'default_ewt_atc.in' => 'Select a valid EWT code.',
            'service_ewt_atc.in' => 'Select a valid EWT code.',
            'default_ewt_rate.*' => 'Enter a rate between 0 and 100%.',
            'service_ewt_rate.*' => 'Enter a rate between 0 and 100%.',
            'payment_terms_days.*' => 'Enter payment terms between 0 and 365 days.',
            'currency.regex' => 'Use a 3-letter currency code, e.g. PHP or USD.',
            'match_mode.*' => 'Select 2-way or 3-way matching.',
            'qty_tolerance_pct.*' => 'Enter a tolerance between 0 and 100%, or leave it empty to use the company default.',
            'price_tolerance_pct.*' => 'Enter a tolerance between 0 and 100%, or leave it empty to use the company default.',
            'price_tolerance_amount.*' => 'Enter an amount of 0 or more, or leave it empty to use the company default.',
            'default_line_type.*' => 'Select a default line type.',
            'is_subcontractor.*' => 'Choose whether this supplier is a subcontractor.',
            'is_preferred.*' => 'Choose whether this is a preferred supplier.',
        ];
    }

    /**
     * Validated attributes ready to fill on the model: EWT rates default to the code's rate,
     * and the currency is forced to PHP while multi-currency is switched off.
     *
     * @return array<string, mixed>
     */
    public function supplierAttributes(): array
    {
        $data = $this->validated();

        foreach (['default_ewt' => 'default_ewt_rate', 'service_ewt' => 'service_ewt_rate'] as $prefix => $rateField) {
            $code = $data[$prefix.'_atc'] ?? null;
            $rate = $data[$rateField] ?? null;

            $data[$rateField] = is_string($code)
                ? (is_numeric($rate) ? (string) $rate : EwtCode::rate($code))
                : null;
        }

        $currency = $data['currency'] ?? null;
        $data['currency'] = PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency) && is_string($currency)
            ? $currency
            : 'PHP';
        $data['is_preferred'] = $this->boolean('is_preferred');
        // With subcontracting switched off the flag is hidden: leave whatever is stored untouched.
        if (PurchasingSetting::current()->enabled(PurchasingFeature::Subcontracting)) {
            $data['is_subcontractor'] = $this->boolean('is_subcontractor');
        } else {
            unset($data['is_subcontractor']);
        }

        return $data;
    }
}
