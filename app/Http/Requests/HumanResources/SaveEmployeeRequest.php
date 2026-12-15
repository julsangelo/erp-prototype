<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Support\PayrollPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

class SaveEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.employees.manage');

        $employee = $this->route('employeeRecord');
        abort_if($employee instanceof Employee && $employee->company_id !== Company::current()->id, 404);

        return true;
    }

    /** @return array<string, list<string|In>> */
    public function rules(): array
    {
        $optionalReference = ['nullable', 'integer', 'min:1'];

        return [
            'legal_name' => ['required', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'work_email' => ['nullable', 'email', 'max:255'],
            'work_phone' => ['nullable', 'string', 'max:50'],
            'hire_date' => ['nullable', 'date_format:Y-m-d'],
            'user_id' => $optionalReference,
            'worksite_id' => $optionalReference,
            'department_id' => $optionalReference,
            'job_position_id' => $optionalReference,
            'employment_classification_id' => $optionalReference,
            'payroll_group_id' => $optionalReference,
            'pay_basis' => ['nullable', Rule::in(array_keys(PayrollPolicy::PAY_BASES))],
            'employee_number' => ['missing'],
            'company_id' => ['missing'],
            'status' => ['missing'],
        ];
    }
}
