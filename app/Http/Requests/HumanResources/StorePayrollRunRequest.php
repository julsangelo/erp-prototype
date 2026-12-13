<?php

namespace App\Http\Requests\HumanResources;

use App\Models\PayrollRun;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class StorePayrollRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.payroll.runs.manage');

        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'company_id' => ['missing'],
            'state' => ['missing'],
            'revision' => ['missing'],
            'frozen_summary' => ['missing'],
            'payroll_group_id' => ['required', 'integer', 'min:1'],
            'payroll_period_id' => ['required', 'integer', 'min:1'],
            'source_cutoff_period_id' => ['nullable', 'integer', 'min:1'],
            'source_cutoff_revision' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'run_type' => ['required', Rule::in(array_keys(PayrollRun::TYPES))],
            'reason' => ['required_unless:run_type,regular', 'prohibited_if:run_type,regular', 'nullable', 'string', 'max:500'],
            'original_run_id' => ['required_if:run_type,adjustment', 'prohibited_if:run_type,regular', 'nullable', 'integer', 'min:1'],
            'pay_date' => ['required_unless:run_type,regular', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
