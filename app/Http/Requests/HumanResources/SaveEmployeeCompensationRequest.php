<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Support\PayrollPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

class SaveEmployeeCompensationRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.payroll.compensation.manage');
        $employee = $this->route('employeeRecord');
        abort_unless($employee instanceof Employee && $employee->company_id === Company::current()->id, 404);

        return true;
    }

    /** @return array<string, list<string|In>> */
    public function rules(): array
    {
        return [
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'pay_basis' => ['required', Rule::in(array_keys(PayrollPolicy::PAY_BASES))],
            'basic_rate' => ['required', 'string', 'regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/'],
            'change_reason' => ['required', 'string', 'max:500'],
            'currency' => ['sometimes', 'in:PHP'],
        ];
    }
}
