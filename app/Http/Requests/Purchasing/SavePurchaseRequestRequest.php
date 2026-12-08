<?php

namespace App\Http\Requests\Purchasing;

use App\Models\Company;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SavePurchaseRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('purchasing.requests.create');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('company_id', Company::current()->id)],
            'needed_by' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'decimal:0,4', 'max:999999999999'],
            'lines.*.uom_id' => ['required', 'integer'],
            'lines.*.needed_by' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.est_unit_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,6', 'max:999999999999'],
            'lines.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'department_id.*' => 'Pick a department from the list.',
            'needed_by.date_format' => 'Enter the needed-by date as a valid date.',
            'lines.required' => 'Add at least one line.',
            'lines.min' => 'Add at least one line.',
            'lines.*.item_id.*' => 'Pick an item.',
            'lines.*.qty.*' => 'Enter a quantity above zero (up to 4 decimals).',
            'lines.*.uom_id.*' => 'Pick a unit.',
            'lines.*.needed_by.*' => 'Enter a valid date.',
            'lines.*.est_unit_cost.*' => 'Enter a cost of 0 or more (up to 6 decimals).',
        ];
    }

    /** @return list<array<string, mixed>> */
    public function lineInput(): array
    {
        $lines = $this->validated('lines');

        return is_array($lines) ? array_values($lines) : [];
    }

    /** @return array{department_id: int|null, needed_by: string|null, notes: string|null} */
    public function headerInput(): array
    {
        $validated = $this->validated();

        return [
            'department_id' => isset($validated['department_id']) ? (int) $validated['department_id'] : null,
            'needed_by' => isset($validated['needed_by']) ? (string) $validated['needed_by'] : null,
            'notes' => isset($validated['notes']) ? (string) $validated['notes'] : null,
        ];
    }
}
