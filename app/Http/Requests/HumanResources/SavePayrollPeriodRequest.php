<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class SavePayrollPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.payroll.settings.manage');

        $group = $this->route('payrollGroup');
        $period = $this->route('period');
        abort_unless($group instanceof PayrollGroup && $group->company_id === Company::current()->id, 404);
        abort_if($period instanceof PayrollPeriod && $period->payroll_group_id !== $group->id, 404);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'cutoff_start' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'cutoff_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:cutoff_start'],
            'pay_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:cutoff_end'],
            'payroll_group_id' => ['missing'],
            'company_id' => ['missing'],
            'kind' => ['missing'],
        ];
    }
}
