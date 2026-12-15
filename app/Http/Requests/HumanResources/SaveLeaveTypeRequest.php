<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\EmploymentClassification;
use App\Models\LeaveType;
use App\Support\LeavePolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaveLeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $type = $this->route('leaveType');
        abort_if($type instanceof LeaveType && $type->company_id !== Company::current()->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => Str::upper(trim($this->input('code')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $hasAccrual = in_array($this->input('accrual_frequency'), ['monthly', 'annually'], true);
        $hasCarryover = $this->filled('carryover_month');
        $paid = $this->input('treatment') === 'paid';

        return [
            'code' => ['required', 'string', 'max:20', 'alpha_dash:ascii'],
            'name' => ['required', 'string', 'max:255'],
            'treatment' => ['required', Rule::in(['paid', 'unpaid'])],
            'unit' => ['required', Rule::in(['working_days'])],
            'employment_classification_id' => ['nullable', 'integer'],
            'minimum_service_days' => ['nullable', 'integer', 'min:0', 'max:36500'],
            'accrual_frequency' => ['required', Rule::in($paid ? ['none', 'monthly', 'annually'] : ['none'])],
            'accrual_days' => [$hasAccrual ? 'required' : 'prohibited', 'nullable', 'regex:/\A[0-9]{1,5}(?:\.(?:0|00|5|50))?\z/'],
            'carryover_month' => [$paid ? 'sometimes' : 'prohibited', 'nullable', 'integer', 'between:1,12'],
            'carryover_limit_days' => [$hasCarryover ? 'required' : 'prohibited', 'nullable', 'regex:/\A[0-9]{1,5}(?:\.(?:0|00|5|50))?\z/'],
            'carryover_expiry_days' => [$hasCarryover ? 'required' : 'prohibited', 'nullable', 'integer', 'between:0,365'],
            'policy_starts_on' => [$hasAccrual || $hasCarryover ? 'required' : 'prohibited', 'nullable', 'date_format:Y-m-d'],
            'is_active' => ['required', 'boolean'],
            'company_id' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'unit.in' => 'Leave supports whole and half working days. Hourly leave is unavailable.',
            'accrual_frequency.in' => 'Choose a supported accrual frequency. Unpaid types cannot accrue leave.',
            'accrual_days.regex' => 'Enter whole or half working days.',
            'carryover_limit_days.regex' => 'Enter whole or half working days.',
        ];
    }

    /** @return array<string, mixed> */
    public function attributesForLeaveType(): array
    {
        $attributes = $this->safe()->except(['accrual_days', 'carryover_limit_days']);
        $classification = $this->validated('employment_classification_id');
        if ($classification !== null) {
            EmploymentClassification::query()->where('company_id', Company::current()->id)->findOrFail($classification);
        }
        $accrual = $this->quantity('accrual_days');
        if ($accrual === 0) {
            throw ValidationException::withMessages(['accrual_days' => 'Enter a positive accrual quantity.']);
        }

        return [
            ...$attributes,
            'employment_classification_id' => $classification,
            'minimum_service_days' => $this->validated('minimum_service_days'),
            'carryover_month' => $this->validated('carryover_month'),
            'carryover_expiry_days' => $this->validated('carryover_expiry_days'),
            'policy_starts_on' => $this->validated('policy_starts_on'),
            'accrual_units' => $accrual,
            'carryover_limit_units' => $this->quantity('carryover_limit_days'),
        ];
    }

    private function quantity(string $field): ?int
    {
        $value = $this->validated($field);
        if ($value === null) {
            return null;
        }
        $units = LeavePolicy::units((string) $value);
        if ($units === null) {
            throw ValidationException::withMessages([$field => 'Enter whole or half working days up to 10,000.']);
        }

        return $units;
    }
}
