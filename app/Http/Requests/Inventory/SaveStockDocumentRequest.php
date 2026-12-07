<?php

namespace App\Http\Requests\Inventory;

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Models\StockDocument;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Header + lines of a draft. Rules that need the database (locations, lots, unit conversion) run in DocumentService.
 *
 * @phpstan-import-type DocumentInput from DocumentService
 * @phpstan-import-type LineInput from DocumentService
 */
class SaveStockDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $document = $this->route('document');

        return $document instanceof StockDocument
            ? Gate::allows('update', $document)
            : Gate::allows('create', StockDocument::class);
    }

    /** @return array<string, list<string|In>> */
    public function rules(): array
    {
        $creating = ! $this->route('document') instanceof StockDocument;

        return [
            'doc_type' => $creating
                ? ['required', Rule::in(array_map(fn (DocumentType $type): string => $type->value, DocumentType::manual()))]
                : ['prohibited'],
            'posting_date' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:255'],
            'partner_name' => ['nullable', 'string', 'max:255'],
            'reason_code_id' => ['nullable', 'integer', 'exists:reason_codes,id'],
            'from_location_id' => ['nullable', 'integer'],
            'to_location_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*' => ['array'],
            'lines.*.id' => ['nullable', 'integer'],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.qty' => ['required', 'numeric', 'gt:0', 'max:99999999999999', 'decimal:0,4'],
            'lines.*.uom_id' => ['required', 'integer'],
            'lines.*.direction' => ['nullable', Rule::in(['gain', 'loss'])],
            'lines.*.from_location_id' => ['nullable', 'integer'],
            'lines.*.to_location_id' => ['nullable', 'integer'],
            'lines.*.lot_id' => ['nullable', 'integer'],
            'lines.*.lot_no' => ['nullable', 'string', 'max:60'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.serial_no' => ['nullable', 'string', 'max:100'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,6'],
            'lines.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'lines.required' => 'Add at least one line.',
            'lines.min' => 'Add at least one line.',
            'lines.*.item_id.required' => 'Select an item.',
            'lines.*.qty.required' => 'Enter a quantity.',
            'lines.*.qty.gt' => 'The quantity must be more than zero.',
            'lines.*.qty.decimal' => 'Use at most four decimal places.',
            'lines.*.uom_id.required' => 'Select a unit.',
            'lines.*.unit_cost.min' => 'The unit cost cannot be negative.',
            'posting_date.required' => 'Enter the posting date.',
            'posting_date.date_format' => 'Enter the posting date as YYYY-MM-DD.',
        ];
    }

    public function documentType(): DocumentType
    {
        return DocumentType::from($this->string('doc_type')->value());
    }

    /** @return DocumentInput */
    public function documentData(): array
    {
        $lines = [];
        $input = $this->input('lines');

        foreach (is_array($input) ? array_values($input) : [] as $line) {
            $line = is_array($line) ? $line : [];
            $lines[] = [
                'id' => $this->nullableInt($line['id'] ?? null),
                'item_id' => (int) $this->scalar($line['item_id'] ?? null),
                'qty' => (string) $this->scalar($line['qty'] ?? null),
                'uom_id' => (int) $this->scalar($line['uom_id'] ?? null),
                'direction' => $this->nullableString($line['direction'] ?? null),
                'from_location_id' => $this->nullableInt($line['from_location_id'] ?? null),
                'to_location_id' => $this->nullableInt($line['to_location_id'] ?? null),
                'lot_id' => $this->nullableInt($line['lot_id'] ?? null),
                'lot_no' => $this->nullableString($line['lot_no'] ?? null),
                'expiry_date' => $this->nullableString($line['expiry_date'] ?? null),
                'serial_no' => $this->nullableString($line['serial_no'] ?? null),
                'unit_cost' => $this->nullableString($line['unit_cost'] ?? null),
                'notes' => $this->nullableString($line['notes'] ?? null),
            ];
        }

        return [
            'posting_date' => $this->string('posting_date')->value(),
            'reference' => $this->nullableString($this->input('reference')),
            'partner_name' => $this->nullableString($this->input('partner_name')),
            'reason_code_id' => $this->nullableInt($this->input('reason_code_id')),
            'from_location_id' => $this->nullableInt($this->input('from_location_id')),
            'to_location_id' => $this->nullableInt($this->input('to_location_id')),
            'notes' => $this->nullableString($this->input('notes')),
            'lines' => $lines,
        ];
    }

    private function scalar(mixed $value): string|int|float
    {
        return is_string($value) || is_int($value) || is_float($value) ? $value : '';
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        $value = filter_var($value, FILTER_VALIDATE_INT);

        return $value === false ? null : $value;
    }
}
