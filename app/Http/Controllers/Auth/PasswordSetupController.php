<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PasswordSetupController extends Controller
{
    public function create(Request $request, string $token): Response
    {
        $email = $request->query('email');

        return Inertia::render('auth/password-setup', [
            'token' => $token,
            'email' => is_string($email) ? $email : '',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:254'],
            'token' => ['required', 'string'],
            'password' => [
                'bail', 'required', 'string', 'confirmed', PasswordRule::min(12),
                function (string $attribute, string $password, Closure $fail): void {
                    if (strlen($password) > 72 || str_contains($password, "\0")) {
                        $fail('Use a password of up to 72 bytes without null characters.');
                    }
                },
            ],
        ]);

        $status = DB::transaction(fn () => Password::reset(
            [...$credentials, 'setup_pending' => true],
            function (User $user, string $password) use ($credentials): void {
                $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

                if (! $user->setup_pending || $user->email !== $credentials['email']) {
                    throw ValidationException::withMessages(['email' => __('passwords.token')]);
                }

                $user->forceFill([
                    'password' => $password,
                    'setup_pending' => false,
                    'email_verified_at' => now(),
                    'remember_token' => Str::random(60),
                ])->save();
            },
        ), attempts: 3);

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __('passwords.token')]);
        }

        Inertia::flash('message', 'Password set. You can now sign in if your account is active.');

        return to_route('login');
    }
}
