<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\Department;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Unique;

class SaveDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.departments.manage');

        $department = $this->route('department');
        abort_if($department instanceof Department && $department->company_id !== Company::current()->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    /** @return array<string, list<string|Unique|Enum>> */
    public function rules(): array
    {
        $department = $this->route('department');

        return [
            'code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('departments', 'code')->where('company_id', Company::current()->id)
                    ->ignore($department instanceof Department ? $department->id : null),
            ],
            'name' => ['required', 'string', 'max:255'],
            'status' => ['sometimes', Rule::enum(RecordStatus::class)],
            'company_id' => ['missing'],
            'created_by' => ['missing'],
            'updated_by' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.required' => 'Enter a department code.',
            'code.max' => 'Use a code with 20 characters or fewer.',
            'code.regex' => 'Use letters, numbers and dashes only.',
            'code.unique' => 'Another department already uses this code.',
            'name.required' => 'Enter the department name.',
            'name.max' => 'Use a name with 255 characters or fewer.',
            'status.*' => 'Select active or archived.',
        ];
    }
}
