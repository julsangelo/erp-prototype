<?php

namespace App\Http\Requests\HumanResources;

use App\Models\Company;
use App\Models\HolidayCalendarEntry;
use Illuminate\Foundation\Http\FormRequest;

class SaveHolidayCalendarEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $entry = $this->route('holidayCalendarEntry');
        abort_if($entry instanceof HolidayCalendarEntry && $entry->company_id !== Company::current()->id, 404);

        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'worksite_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'label' => ['required', 'string', 'max:255'],
            'classification' => ['required', 'string', 'max:255'],
            'source' => ['required', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
            'company_id' => ['missing'],
        ];
    }
}
