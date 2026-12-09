<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\JobPosition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class SaveJobPositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.positions.manage');

        $position = $this->route('position');
        abort_if($position instanceof JobPosition && $position->company_id !== Company::current()->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    /** @return array<string, list<string|Unique>> */
    public function rules(): array
    {
        $position = $this->route('position');

        return [
            'code' => $position instanceof JobPosition ? ['missing'] : [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('job_positions', 'code')->where('company_id', Company::current()->id),
            ],
            'title' => ['required', 'string', 'max:255'],
            'department_id' => ['required', 'integer', 'min:1'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'company_id' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.unique' => 'Another position already uses this code.'];
    }
}
