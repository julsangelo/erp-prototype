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
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Validator;

/**
 * Add or edit a department: code, name, status, head, deputy, cost centre and the users assigned to it.
 * A head or deputy must be an active user who can approve purchase requests or orders.
 */
class SaveDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('settings.departments.manage');
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        $costCentre = $this->input('cost_centre_code');

        $this->merge([
            'code' => is_string($code) ? strtoupper(trim($code)) : $code,
            'cost_centre_code' => is_string($costCentre) && trim($costCentre) !== '' ? strtoupper(trim($costCentre)) : null,
        ]);
    }

    /** @return array<string, list<string|Unique|Enum|Exists>> */
    public function rules(): array
    {
        $department = $this->route('department');

        return [
            'code' => [
                'required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('departments', 'code')
                    ->where('company_id', Company::current()->id)
                    ->ignore($department instanceof Department ? $department->id : null),
            ],
            'name' => ['required', 'string', 'max:255'],
            'status' => [$department instanceof Department ? 'required' : 'sometimes', Rule::enum(RecordStatus::class)],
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
                    }
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.required' => 'Enter a department code.',
            'code.max' => 'Use a code with 20 characters or fewer.',
            'code.regex' => 'Use letters, numbers and dashes only.',
            'code.unique' => 'Another department already uses this code.',
            'name.required' => 'Enter the department name.',
            'name.max' => 'Use a name with 255 characters or fewer.',
            'status.*' => 'Select active or archived.',
            'head_user_id.*' => 'Select a valid user.',
            'deputy_user_id.different' => 'The deputy must be someone other than the head.',
            'deputy_user_id.*' => 'Select a valid user.',
            'cost_centre_code.max' => 'Use a cost centre code with 30 characters or fewer.',
            'cost_centre_code.*' => 'Enter a valid cost centre code.',
            'user_ids.*' => 'Select valid users.',
        ];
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

    private function optionalId(string $field): ?int
    {
        $value = $this->input($field);

        return is_numeric($value) ? (int) $value : null;
    }
}
