<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\WorkShift;
use App\Support\ShiftPattern;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

class SaveWorkShiftRequest extends FormRequest
{
    public function authorize(): bool
    {
        $shift = $this->route('workShift');
        abort_if($shift instanceof WorkShift && $shift->company_id !== Company::current()->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $this->mergeIfMissing(['timezone' => ShiftPattern::DefaultTimezone]);
        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    /** @return array<string, list<string|Unique>> */
    public function rules(): array
    {
        $shift = $this->route('workShift');

        return [
            'code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('work_shifts')->where('company_id', Company::current()->id)
                    ->ignore($shift instanceof WorkShift ? $shift->id : null),
            ],
            'name' => ['required', 'string', 'max:255'],
            'timezone' => ['required', 'string', 'max:255', 'timezone'],
            'starts_at' => ['required', 'date_format:H:i'],
            'ends_at' => ['required', 'date_format:H:i'],
            'ends_next_day' => ['required', 'boolean'],
            'work_date_attribution' => ['required', 'in:start,end'],
            'holiday_rest_day' => ['required', 'in:'.implode(',', array_keys(ShiftPattern::HolidayRestDayOptions))],
            'working_days' => ['required', 'array', 'list', 'max:7'],
            'working_days.*' => ['required', 'integer', 'between:1,7', 'distinct'],
            'breaks' => ['present', 'array', 'list', 'max:24'],
            'breaks.*' => ['required', 'array:offset,minutes,paid'],
            'breaks.*.offset' => ['required', 'integer', 'between:0,1439'],
            'breaks.*.minutes' => ['required', 'integer', 'between:1,1439'],
            'breaks.*.paid' => ['required', 'boolean'],
            'company_id' => ['missing'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $shift = new WorkShift($this->shiftAttributes());
            try {
                $shift->pattern();
            } catch (InvalidArgumentException $exception) {
                $validator->errors()->add('pattern', $exception->getMessage());
            }
        }];
    }

    /** @return array<string, mixed> */
    public function shiftAttributes(): array
    {
        $data = $this->validated();
        $data['working_days'] = array_map(intval(...), $data['working_days']);
        sort($data['working_days']);
        $data['breaks'] = array_map(fn (array $break): array => [
            'offset' => (int) $break['offset'],
            'minutes' => (int) $break['minutes'],
            'paid' => (bool) $break['paid'],
        ], $data['breaks']);
        usort($data['breaks'], fn (array $first, array $second): int => $first['offset'] <=> $second['offset']);

        return $data;
    }
}
