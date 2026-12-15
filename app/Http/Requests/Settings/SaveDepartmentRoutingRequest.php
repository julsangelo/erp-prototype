<?php

namespace App\Http\Requests\Settings;

use App\Approvals\ApproverDirectory;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Purchasing\Enums\RecordStatus;
use App\UserStatus;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Validator;

/**
 * Set a department's approval routing: head, deputy, cost centre and the users assigned to it. The
 * department record itself (code, name, status) belongs to HR > Departments and cannot change here.
 *
 * A head or deputy must be an active user who can approve purchase requests or orders, and may lead one
 * active department only (they are always members of the department they lead, and a user belongs to one
 * department).
 */
class SaveDepartmentRoutingRequest extends FormRequest
{
    public const string HR_OWNED_MESSAGE = 'Department code, name and status are maintained in HR > Departments.';

    public function authorize(): bool
    {
        Gate::authorize('settings.departments.manage');

        $department = $this->route('department');
        abort_if($department instanceof Department && $department->company_id !== Company::current()->id, 404);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $costCentre = $this->input('cost_centre_code');

        $this->merge([
            'cost_centre_code' => is_string($costCentre) && trim($costCentre) !== '' ? strtoupper(trim($costCentre)) : null,
        ]);
    }

    /** @return array<string, list<string|Exists>> */
    public function rules(): array
    {
        return [
            'code' => ['prohibited'],
            'name' => ['prohibited'],
            'status' => ['prohibited'],
            'head_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'deputy_user_id' => ['nullable', 'integer', Rule::exists('users', 'id'), 'different:head_user_id'],
            'cost_centre_code' => ['nullable', 'string', 'max:30'],
            'user_ids' => ['sometimes', 'array', 'list', 'max:500'],
            'user_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $department = $this->department();

                if ($department->status !== RecordStatus::Active) {
                    $validator->errors()->add('department', "{$department->code} is inactive. Reactivate it in HR > Departments before changing its routing.");

                    return;
                }

                $leaders = $this->leadersElsewhere($department);
                // Someone who already leads this department (e.g. after HR reactivated another department they lead) keeps their place here.
                $leadsHere = array_filter([$department->head_user_id, $department->deputy_user_id]);

                foreach (['head_user_id', 'deputy_user_id'] as $field) {
                    if ($validator->errors()->has($field)) {
                        continue;
                    }

                    $id = $this->input($field);
                    $user = is_numeric($id) ? User::query()->find((int) $id) : null;

                    if ($user === null) {
                        continue;
                    }

                    if ($user->status !== UserStatus::Active || $user->setup_pending) {
                        $validator->errors()->add($field, "{$user->name} is not an active user. Pick someone else.");
                    } elseif (! ApproverDirectory::canHeadDepartment($user)) {
                        $validator->errors()->add($field, "{$user->name} cannot approve purchase requests or orders. Pick someone with an approve permission.");
                    } elseif (isset($leaders[$user->id]) && ! in_array($user->id, $leadsHere, true)) {
                        [$role, $code] = $leaders[$user->id];
                        $validator->errors()->add($field, "{$user->name} already {$role} {$code}.");
                    }
                }

                foreach ($this->userIds() ?? [] as $userId) {
                    if (isset($leaders[$userId]) && ! in_array($userId, $leadsHere, true) && ! $validator->errors()->has('user_ids')) {
                        [$role, $code] = $leaders[$userId];
                        $name = User::query()->whereKey($userId)->value('name');
                        $validator->errors()->add('user_ids', "{$name} {$role} {$code}, so they stay in {$code}. Change {$code}'s head or deputy first.");
                    }
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.prohibited' => self::HR_OWNED_MESSAGE,
            'name.prohibited' => self::HR_OWNED_MESSAGE,
            'status.prohibited' => self::HR_OWNED_MESSAGE,
            'head_user_id.*' => 'Select a valid user.',
            'deputy_user_id.different' => 'The deputy must be someone other than the head.',
            'deputy_user_id.*' => 'Select a valid user.',
            'cost_centre_code.max' => 'Use a cost centre code with 30 characters or fewer.',
            'cost_centre_code.*' => 'Enter a valid cost centre code.',
            'user_ids.*' => 'Select valid users.',
        ];
    }

    public function department(): Department
    {
        $department = $this->route('department');
        abort_unless($department instanceof Department, 404);

        return $department;
    }

    public function headUserId(): ?int
    {
        return $this->optionalId('head_user_id');
    }

    public function deputyUserId(): ?int
    {
        return $this->optionalId('deputy_user_id');
    }

    public function costCentreCode(): ?string
    {
        $value = $this->input('cost_centre_code');

        return is_string($value) ? $value : null;
    }

    /**
     * Users assigned to the department, or null when the form did not send the list (members unchanged).
     *
     * @return list<int>|null
     */
    public function userIds(): ?array
    {
        if (! $this->has('user_ids')) {
            return null;
        }

        $ids = $this->input('user_ids');

        return array_values(array_unique(array_map(intval(...), is_array($ids) ? array_filter($ids, is_numeric(...)) : [])));
    }

    /**
     * Heads and deputies of the company's other active departments.
     *
     * @return array<int, array{string, string}> user id => [role verb, department code]
     */
    private function leadersElsewhere(Department $department): array
    {
        $leaders = [];

        $others = Department::query()
            ->where('company_id', Company::current()->id)
            ->where('status', RecordStatus::Active)
            ->whereKeyNot($department->id)
            ->where(fn ($query) => $query->whereNotNull('head_user_id')->orWhereNotNull('deputy_user_id'))
            ->orderBy('code')
            ->get(['id', 'code', 'head_user_id', 'deputy_user_id']);

        foreach ($others as $other) {
            if ($other->head_user_id !== null) {
                $leaders[$other->head_user_id] ??= ['heads', $other->code];
            }

            if ($other->deputy_user_id !== null) {
                $leaders[$other->deputy_user_id] ??= ['is the deputy of', $other->code];
            }
        }

        return $leaders;
    }

    private function optionalId(string $field): ?int
    {
        $value = $this->input($field);

        return is_numeric($value) ? (int) $value : null;
    }
}
