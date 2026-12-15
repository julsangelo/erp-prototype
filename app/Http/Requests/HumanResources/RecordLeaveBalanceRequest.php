<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Support\LeavePolicy;
use App\Support\ShiftPattern;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

class RecordLeaveBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employeeRecord');
        abort_unless($employee instanceof Employee && $employee->company_id === Company::current()->id, 404);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'leave_type' => ['required', 'integer'],
            'kind' => ['required', 'in:opening,adjustment'],
            'days' => ['required', 'regex:/\A-?[0-9]{1,5}(?:\.(?:0|00|5|50))?\z/'],
            'effective_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(ShiftPattern::DefaultTimezone)->toDateString()],
            'reason' => ['required', 'string', 'max:1000'],
            'transaction' => ['required', 'uuid'],
            'company_id' => ['missing'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['days.regex' => 'Enter whole or half working days.'];
    }

    public function units(): int
    {
        $units = LeavePolicy::units((string) $this->validated('days'));
        if ($units === null || $units === 0) {
            throw ValidationException::withMessages(['days' => 'Enter a non-zero whole or half-day quantity up to 10,000 days.']);
        }

        return $units;
    }
}
