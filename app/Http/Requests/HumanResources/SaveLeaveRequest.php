<?php

namespace App\Http\Requests\HumanResources;

use Illuminate\Foundation\Http\FormRequest;

class SaveLeaveRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->mergeIfMissing(['half_days' => []]);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'employee_id' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'integer', 'min:1'],
            'revision' => [$this->isMethod('PATCH') ? 'required' : 'prohibited', 'integer', 'min:1'],
            'leave_type_id' => ['required', 'integer', 'min:1'],
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'before_or_equal:9999-12-31'],
            'half_days' => ['present', 'array', 'list'],
            'half_days.*' => ['required', 'array:date,portion'],
            'half_days.*.date' => ['required', 'date_format:Y-m-d', 'distinct', 'after_or_equal:starts_on', 'before_or_equal:ends_on'],
            'half_days.*.portion' => ['required', 'in:first,second'],
        ];
    }
}
