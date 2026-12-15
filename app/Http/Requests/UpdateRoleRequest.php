<?php

namespace App\Http\Requests;

use App\Auth\PermissionCatalogue;
use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

class UpdateRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $role = $this->route('role');

        return $role instanceof Role && Gate::allows('update', $role);
    }

    /** @return array<string, list<string|Exists|Unique>> */
    public function rules(): array
    {
        $nameIsUnique = Rule::unique('roles', 'name');
        $role = $this->route('role');

        if ($role instanceof Role) {
            $nameIsUnique->ignore($role);
        }

        return [
            'name' => ['bail', 'required', 'string', 'max:255', $nameIsUnique],
            'description' => ['nullable', 'string', 'max:1000'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['bail', 'string', 'distinct', Rule::exists('permissions', 'key')->whereNotIn('key', array_keys(PermissionCatalogue::LEGACY_HR_GRANTS))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter a role name.',
            'name.max' => 'Use a role name with 255 characters or fewer.',
            'name.unique' => 'Another role already uses this name.',
            'description.max' => 'Use a description with 1,000 characters or fewer.',
            'permissions.present' => 'Send the list of granted permissions.',
            'permissions.array' => 'Send the list of granted permissions.',
            'permissions.*.string' => 'Select valid permissions.',
            'permissions.*.distinct' => 'List each permission once.',
            'permissions.*.exists' => 'Select valid permissions.',
        ];
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        $keys = [];

        foreach ((array) $this->validated('permissions') as $key) {
            if (is_string($key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    public function description(): ?string
    {
        $description = $this->validated('description');

        return is_string($description) && $description !== '' ? $description : null;
    }
}
