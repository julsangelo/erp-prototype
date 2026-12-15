<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\EmploymentClassification;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SaveEmploymentClassificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.settings.manage');

        $record = $this->route('classification');
        abort_if($record instanceof EmploymentClassification && $record->company_id !== Company::current()->id, 404);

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
        return [
            'code' => $this->route('classification') instanceof EmploymentClassification ? ['missing'] : [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('employment_classifications', 'code')->where('company_id', Company::current()->id),
            ],
            'name' => ['required', 'string', 'max:255'],
            'company_id' => ['missing'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
