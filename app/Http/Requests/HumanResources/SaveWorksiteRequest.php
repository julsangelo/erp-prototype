<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\Worksite;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class SaveWorksiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.organization.manage');

        $worksite = $this->route('worksite');
        abort_if($worksite instanceof Worksite && $worksite->company_id !== Company::current()->id, 404);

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
        $worksite = $this->route('worksite');

        return [
            'code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('worksites', 'code')->where('company_id', Company::current()->id)
                    ->ignore($worksite instanceof Worksite ? $worksite->id : null),
            ],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:2000'],
            'timezone' => ['required', 'string', 'timezone'],
            'is_active' => ['sometimes', 'boolean'],
            'company_id' => ['missing'],
            'created_by' => ['missing'],
            'updated_by' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['code.unique' => 'Another worksite already uses this code.'];
    }
}
