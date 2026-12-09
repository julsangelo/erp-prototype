<?php

namespace App\Http\Requests\Purchasing;

use App\Approvals\ApproverType;
use App\Models\Company;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\RecordStatus;
use App\UserStatus;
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
 * (VAT inclusive) for one department (null = any) with up to three approval steps in order.
 * A step targets a role, the head of the requesting department or a named user; the last two
 * need a fallback role for when that person cannot approve.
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
        $targets = ApproverType::DepartmentHead->value.','.ApproverType::User->value;

        return [
            'document_type' => ['required', Rule::enum(ApprovalDocumentType::class)->only(ApprovalDocumentType::matrixTypes())],
            'bands' => ['present', 'array', 'list', 'max:20'],
            'bands.*' => ['array'],
            'bands.*.department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('company_id', Company::current()->id)],
            'bands.*.min_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'bands.*.max_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999999'],
            'bands.*.approvers' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_STEPS],
            'bands.*.approvers.*' => ['array'],
            'bands.*.approvers.*.type' => ['required', Rule::enum(ApproverType::class)],
            'bands.*.approvers.*.role_id' => ['bail', 'nullable', 'required_if:bands.*.approvers.*.type,'.ApproverType::Role->value, 'integer', Rule::exists('roles', 'id')],
            'bands.*.approvers.*.user_id' => ['bail', 'nullable', 'required_if:bands.*.approvers.*.type,'.ApproverType::User->value, 'integer', Rule::exists('users', 'id')],
            'bands.*.approvers.*.fallback_role_id' => ['bail', 'nullable', 'required_if:bands.*.approvers.*.type,'.$targets, 'integer', Rule::exists('roles', 'id')],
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

                $type = $this->documentType();
                $byDepartment = [];
                $approverRoleIds = Role::idsWithPermission($type->approvePermission());
                $documents = strtolower($type->pluralLabel());

                foreach ($this->bands() as $index => $band) {
                    $roles = [];
                    $users = [];

                    if ($band['department_id'] !== null
                        && Department::query()->whereKey($band['department_id'])->value('status') === RecordStatus::Archived) {
                        $validator->errors()->add("bands.{$index}.department_id", 'This department is archived. Pick an active department.');

                        return;
                    }

                    foreach ($band['approvers'] as $step => $approver) {
                        if ($approver['fallback_role_id'] !== null && ! in_array($approver['fallback_role_id'], $approverRoleIds, true)) {
                            $roleName = Role::query()->whereKey($approver['fallback_role_id'])->value('name');
                            $validator->errors()->add("bands.{$index}.approvers.{$step}.fallback_role_id", "{$roleName} cannot approve {$documents}. Pick a role with the approve permission.");

                            return;
                        }

                        if ($approver['type'] === ApproverType::Role) {
                            $roles[] = $approver['role_id'];
                        }

                        if ($approver['type'] === ApproverType::User && $approver['user_id'] !== null) {
                            $users[] = $approver['user_id'];
                            $message = $this->namedUserProblem($approver['user_id'], $type);

                            if ($message !== null) {
                                $validator->errors()->add("bands.{$index}.approvers.{$step}.user_id", $message);

                                return;
                            }
                        }
                    }

                    if (count(array_unique($roles)) !== count($roles)) {
                        $validator->errors()->add("bands.{$index}.approvers", 'Pick a different role for each step.');

                        return;
                    }

                    if (count(array_unique($users)) !== count($users)) {
                        $validator->errors()->add("bands.{$index}.approvers", 'Pick a different person for each step.');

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
            'bands.*.approvers.required' => 'Pick at least one approver.',
            'bands.*.approvers.min' => 'Pick at least one approver.',
            'bands.*.approvers.max' => 'Use at most '.self::MAX_STEPS.' approvers.',
            'bands.*.approvers.*.type.*' => 'Select who approves this step.',
            'bands.*.approvers.*.role_id.required_if' => 'Select the approver role.',
            'bands.*.approvers.*.role_id.*' => 'Select a valid role.',
            'bands.*.approvers.*.user_id.required_if' => 'Select the person who approves this step.',
            'bands.*.approvers.*.user_id.*' => 'Select a valid user.',
            'bands.*.approvers.*.fallback_role_id.required_if' => 'Select a fallback role for when this person cannot approve.',
            'bands.*.approvers.*.fallback_role_id.*' => 'Select a valid role.',
        ];
    }

    public function documentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::from($this->string('document_type')->value());
    }

    /**
     * Bands with their steps; fields that do not apply to a step's type are dropped.
     *
     * @return list<array{department_id: int|null, min_amount: string, max_amount: string|null, approvers: list<array{type: ApproverType, role_id: int|null, user_id: int|null, fallback_role_id: int|null}>}>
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
            $approvers = [];

            foreach (is_array($band['approvers'] ?? null) ? $band['approvers'] : [] as $approver) {
                $approver = is_array($approver) ? $approver : [];
                $type = ApproverType::tryFrom(is_string($approver['type'] ?? null) ? $approver['type'] : '') ?? ApproverType::Role;

                $approvers[] = [
                    'type' => $type,
                    'role_id' => $type === ApproverType::Role ? $this->id($approver['role_id'] ?? null) : null,
                    'user_id' => $type === ApproverType::User ? $this->id($approver['user_id'] ?? null) : null,
                    'fallback_role_id' => $type->needsFallback() ? $this->id($approver['fallback_role_id'] ?? null) : null,
                ];
            }

            $bands[] = [
                'department_id' => is_numeric($department) ? (int) $department : null,
                'min_amount' => (string) BigDecimal::of(is_numeric($band['min_amount'] ?? null) ? (string) $band['min_amount'] : '0'),
                'max_amount' => is_numeric($max) ? (string) BigDecimal::of((string) $max) : null,
                'approvers' => $approvers,
            ];
        }

        return $bands;
    }

    private function id(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** Why a named user cannot approve this document type, or null when they can. */
    private function namedUserProblem(int $userId, ApprovalDocumentType $type): ?string
    {
        $user = User::query()->find($userId);

        if ($user === null) {
            return 'Select a valid user.';
        }

        if ($user->status !== UserStatus::Active || $user->setup_pending) {
            return "{$user->name} is not an active user. Pick someone else.";
        }

        if (! $user->hasPermission($type->approvePermission())) {
            $documents = strtolower($type->pluralLabel());

            return "{$user->name} cannot approve {$documents}. Pick someone with the approve permission.";
        }

        return null;
    }
}
