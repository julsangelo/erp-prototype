<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\PayrollStatutoryRuleVersion;
use App\Support\PayrollPolicy;
use App\Support\StatutoryRuleTable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SavePayrollStatutoryRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.payroll.rules.manage');
        $version = $this->route('payrollStatutoryRuleVersion');
        abort_if($version instanceof PayrollStatutoryRuleVersion && $version->company_id !== Company::current()->id, 404);

        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $withholding = $this->input('agency') === 'bir';
        $amount = ['nullable', 'string', 'regex:'.StatutoryRuleTable::Money];
        $rate = ['nullable', 'string', 'regex:'.StatutoryRuleTable::Rate];

        return [
            'company_id' => ['missing'],
            'status' => ['missing'],
            'revision' => $this->route('payrollStatutoryRuleVersion') === null ? ['missing'] : ['required', 'integer', 'min:1'],
            'agency' => ['required', Rule::in(array_keys(PayrollStatutoryRuleVersion::AGENCIES))],
            'table_frequency' => ['required', Rule::in($withholding ? array_keys(PayrollPolicy::FREQUENCIES) : ['monthly'])],
            'distribution' => ['required', Rule::in($withholding ? ['per_period'] : ['month_end', 'month_to_date'])],
            'rounding_mode' => ['required', Rule::in(array_keys(PayrollStatutoryRuleVersion::ROUNDING))],
            'rounding_scale' => ['required', 'integer', 'between:0,2'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'effective_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'source_url' => ['nullable', 'url:https', 'max:2048'],
            'source_reference' => ['nullable', 'string', 'max:255'],
            'source_published_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'source_effective_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'source_coverage_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'brackets' => ['sometimes', 'array', 'list', 'max:150'],
            'brackets.*' => ['required', 'array:lower,upper,'.implode(',', [...StatutoryRuleTable::AmountFields, ...StatutoryRuleTable::RateFields])],
            'brackets.*.lower' => ['required', 'string', 'regex:'.StatutoryRuleTable::Money],
            'brackets.*.upper' => $amount,
            ...array_fill_keys(array_map(fn (string $field): string => "brackets.*.{$field}", StatutoryRuleTable::AmountFields), $amount),
            ...array_fill_keys(array_map(fn (string $field): string => "brackets.*.{$field}", StatutoryRuleTable::RateFields), $rate),
            'earning_treatments' => ['sometimes', 'array', 'list', 'max:500'],
            'earning_treatments.*' => ['required', 'array:component_id,treatment,exemption_group,annual_cap'],
            'earning_treatments.*.component_id' => ['required', 'integer', 'min:1', 'distinct'],
            'earning_treatments.*.treatment' => ['required', Rule::in($withholding ? ['included', 'excluded', 'annual_exemption'] : ['included', 'excluded'])],
            'earning_treatments.*.exemption_group' => ['exclude_unless:earning_treatments.*.treatment,annual_exemption', 'required', 'string', 'regex:/\A[A-Z][A-Z0-9_]{0,31}\z/'],
            'earning_treatments.*.annual_cap' => ['exclude_unless:earning_treatments.*.treatment,annual_exemption', 'required', 'string', 'regex:'.StatutoryRuleTable::Money, 'numeric', 'gt:0'],
        ];
    }
}
