<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\PayrollComponent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SavePayrollComponentRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.payroll.components.manage');
        $component = $this->route('payrollComponent');
        abort_if($component instanceof PayrollComponent && $component->company_id !== Company::current()->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($code = $this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $component = $this->route('payrollComponent');
        $category = $component instanceof PayrollComponent ? $component->category : $this->input('category');
        $contribution = in_array($category, PayrollComponent::CONTRIBUTION_CATEGORIES, true);

        return [
            'company_id' => ['missing'],
            'classification' => ['missing'],
            'value_units' => ['missing'],
            'code' => $component instanceof PayrollComponent ? ['missing'] : ['required', 'string', 'max:32', 'regex:/\A[A-Z0-9][A-Z0-9-]*\z/'],
            'label' => ['required', 'string', 'max:255'],
            'category' => $component instanceof PayrollComponent ? ['missing'] : ['required', Rule::in(array_keys(PayrollComponent::CATEGORIES))],
            'calculation_mode' => ['required', Rule::in(array_keys(PayrollComponent::MODES))],
            'value' => [$contribution ? 'required' : 'nullable', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/'],
            'tax_treatment' => ['required', Rule::in(array_keys(PayrollComponent::TAX))],
            'contribution_treatment' => ['required', Rule::in(array_keys(PayrollComponent::BASIS))],
            'contribution_scheme' => [$contribution ? 'required' : 'prohibited', 'nullable', Rule::in(array_keys(PayrollComponent::CONTRIBUTION_SCHEMES))],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['value.regex' => 'Enter a decimal with up to 14 whole digits and four decimal places.'];
    }
}
