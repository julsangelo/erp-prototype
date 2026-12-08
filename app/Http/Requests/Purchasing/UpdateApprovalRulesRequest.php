<?php

namespace App\Http\Requests\Purchasing;

use App\Models\Company;
use App\Purchasing\Enums\ApprovalDocumentType;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Validator;

/**
 * Replaces the whole approval matrix of one document type. Each band is an amount range
 * (VAT inclusive) for one department (null = any) with up to three approver roles in order.
 */
class UpdateApprovalRulesRequest extends FormRequest
{
    public const int MAX_STEPS = 3;

    public function authorize(): bool
    {
        return Gate::allows('purchasing.settings.manage');
    }

    /** @return array<string, list<string|Enum|Exists>> */
    public function rules(): array
    {
        return [
            'document_type' => ['required', Rule::enum(ApprovalDocumentType::class)->only(ApprovalDocumentType::matrixTypes())],
            'bands' => ['present', 'array', 'list', 'max:20'],
            'bands.*' => ['array'],
            'bands.*.department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('company_id', Company::current()->id)],
            'bands.*.min_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'bands.*.max_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'bands.*.approver_role_ids' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_STEPS],
            'bands.*.approver_role_ids.*' => ['bail', 'integer', Rule::exists('roles', 'id')],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $byDepartment = [];

                foreach ($this->bands() as $index => $band) {
                    if (count(array_unique($band['approver_role_ids'])) !== count($band['approver_role_ids'])) {
                        $validator->errors()->add("bands.{$index}.approver_role_ids", 'Pick a different role for each step.');

                        return;
                    }

                    if ($band['max_amount'] !== null && BigDecimal::of($band['max_amount'])->isLessThan($band['min_amount'])) {
                        $validator->errors()->add("bands.{$index}.max_amount", 'The upper amount must be at least the lower amount.');

                        return;
                    }

                    $byDepartment[$band['department_id'] ?? 0][] = [$index, $band];
                }

                foreach ($byDepartment as $bands) {
                    usort($bands, fn (array $a, array $b): int => BigDecimal::of($a[1]['min_amount'])->compareTo($b[1]['min_amount']));

                    for ($i = 1; $i < count($bands); $i++) {
                        $previous = $bands[$i - 1][1];
                        [$index, $band] = $bands[$i];

                        if ($previous['max_amount'] === null || BigDecimal::of($band['min_amount'])->isLessThanOrEqualTo($previous['max_amount'])) {
                            $validator->errors()->add("bands.{$index}.min_amount", 'This band overlaps another band for the same department.');
                        }
                    }
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'document_type.*' => 'Select purchase requests or purchase orders.',
            'bands.present' => 'Send the list of amount bands.',
            'bands.array' => 'Send the list of amount bands.',
            'bands.list' => 'Send the list of amount bands.',
            'bands.max' => 'Use at most 20 bands.',
            'bands.*.department_id.*' => 'Select a valid department.',
            'bands.*.min_amount.required' => 'Enter the lower amount.',
            'bands.*.min_amount.*' => 'Enter an amount of 0 or more (2 decimals).',
            'bands.*.max_amount.*' => 'Enter an amount of 0 or more (2 decimals), or leave it empty for no limit.',
            'bands.*.approver_role_ids.required' => 'Pick at least one approver.',
            'bands.*.approver_role_ids.min' => 'Pick at least one approver.',
            'bands.*.approver_role_ids.max' => 'Use at most '.self::MAX_STEPS.' approvers.',
            'bands.*.approver_role_ids.*.*' => 'Select a valid role.',
        ];
    }

    public function documentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::from($this->string('document_type')->value());
    }

    /**
     * @return list<array{department_id: int|null, min_amount: string, max_amount: string|null, approver_role_ids: list<int>}>
     */
    public function bands(): array
    {
        $bands = [];
        $input = $this->input('bands');

        foreach (is_array($input) ? $input : [] as $band) {
            if (! is_array($band)) {
                continue;
            }

            $department = $band['department_id'] ?? null;
            $max = $band['max_amount'] ?? null;
            $roles = is_array($band['approver_role_ids'] ?? null) ? $band['approver_role_ids'] : [];

            $bands[] = [
                'department_id' => is_numeric($department) ? (int) $department : null,
                'min_amount' => (string) BigDecimal::of(is_numeric($band['min_amount'] ?? null) ? (string) $band['min_amount'] : '0'),
                'max_amount' => is_numeric($max) ? (string) BigDecimal::of((string) $max) : null,
                'approver_role_ids' => array_values(array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $roles)),
            ];
        }

        return $bands;
    }
}
