<?php

namespace App\Http\Requests;

use App\Models\User;
use App\UserStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

class SaveUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->route('user');

        return $user instanceof User
            ? Gate::allows('update', $user)
            : Gate::allows('create', User::class);
    }

    /** @return array<string, list<string|Enum|Exists|Unique>> */
    public function rules(): array
    {
        $emailIsUnique = Rule::unique('users', 'email');
        $user = $this->route('user');

        if ($user instanceof User) {
            $emailIsUnique->ignore($user);
        }

        return [
            'name' => ['bail', 'required', 'string', 'max:255'],
            'email' => ['bail', 'required', 'string', 'email', 'max:254', $emailIsUnique],
            'role_id' => ['bail', 'required', 'integer', Rule::exists('roles', 'id')],
            'status' => ['required', Rule::enum(UserStatus::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the user’s full name.',
            'email.required' => 'Enter the user’s email address.',
            'email.email' => 'Enter a valid email address.',
            'email.unique' => self::duplicateEmailMessage(),
            'role_id.required' => 'Select a role.',
            'role_id.integer' => 'Select a valid role.',
            'role_id.exists' => 'Select a valid role.',
            'status.required' => 'Select a status.',
            'status.enum' => 'Select a valid status.',
        ];
    }

    public static function duplicateEmailMessage(): string
    {
        return 'A user with this email address already exists.';
    }
}
