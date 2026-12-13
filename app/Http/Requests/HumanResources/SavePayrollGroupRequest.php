<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\PayrollGroup;
use App\Support\PayrollPolicy;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SavePayrollGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.payroll.settings.manage');

        $record = $this->route('payrollGroup');
        abort_if($record instanceof PayrollGroup && $record->company_id !== Company::current()->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $runInputs = [];
        foreach (PayrollPolicy::RUN_INPUTS as $field => $options) {
            $runInputs[$field] = ['nullable', Rule::in(array_keys($options))];
        }

        return [
            ...$runInputs,
            'code' => $this->route('payrollGroup') instanceof PayrollGroup ? ['missing'] : [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('payroll_groups', 'code')->where('company_id', Company::current()->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'company_id' => ['missing'],
            'currency' => ['required', Rule::in(['PHP'])],
            'timezone' => ['required', 'timezone'],
            'pay_basis' => ['required', Rule::in(array_keys(PayrollPolicy::PAY_BASES))],
            'frequency' => ['required', Rule::in(array_keys(PayrollPolicy::FREQUENCIES))],
            'proration_method' => ['nullable', Rule::in(array_keys(PayrollPolicy::PRORATION_METHODS))],
            'holiday_treatment' => ['nullable', Rule::in(array_keys(PayrollPolicy::HOLIDAY_TREATMENTS))],
            'scheduled_days' => ['nullable', $this->scheduledAmount(...)],
            'scheduled_hours' => ['nullable', $this->scheduledAmount(...)],
            'rounding_mode' => ['nullable', Rule::in(array_keys(PayrollPolicy::ROUNDING_MODES))],
            'rounding_scale' => ['nullable', 'integer', 'min:0', 'max:'.PayrollPolicy::MAX_ROUNDING_SCALE],
        ];
    }

    private function scheduledAmount(string $attribute, mixed $value, Closure $fail): void
    {
        if (! PayrollPolicy::isScheduledAmount($value)) {
            $fail('Enter a positive decimal with up to four digits before and after the decimal point.');
        }
    }
}
