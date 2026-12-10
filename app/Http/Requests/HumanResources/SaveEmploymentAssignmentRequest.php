<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SaveEmploymentAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.employees.manage');
        $employee = $this->route('employeeRecord');
        abort_unless($employee instanceof Employee && $employee->company_id === Company::current()->id, 404);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'assignment_version' => ['sometimes', 'required', 'string', 'regex:/\A[0-9a-f]{64}\z/'],
            ...array_fill_keys([...EmploymentAssignment::ORGANIZATION_FIELDS, 'manager_id'], ['present', 'nullable', 'integer', 'min:1']),
        ];
    }
}
