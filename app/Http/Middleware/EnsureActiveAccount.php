<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\UserStatus;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $user->status === UserStatus::Inactive) {
            $feedback = Inertia::getFlashed($request)['userAction'] ?? null;

            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($feedback !== null) {
                Inertia::flash('userAction', $feedback);
            } elseif ($request->routeIs('users.store', 'users.update', 'users.destroy')) {
                Inertia::flash('userAction', [
                    'type' => 'error',
                    'message' => 'Your account is inactive. Sign in with an active account to continue.',
                ]);
            }

            return to_route('login');
        }

        return $next($request);
    }
}
