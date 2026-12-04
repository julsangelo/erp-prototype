<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordSetupController;
use App\Http\Controllers\UserController;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

Route::middleware('auth')->group(function (): void {
    Route::get('home', fn (): Response|RedirectResponse => Gate::allows('viewAny', User::class)
        ? to_route('users.index')
        : Inertia::render('welcome'))->name('home');
    Route::post('users/{user}/password-setup', [UserController::class, 'resendSetupLink'])->name('users.resend-setup');
    Route::resource('users', UserController::class);
});

Route::get('login', fn (): RedirectResponse => to_route('login'));
Route::get('sign-in', fn (): RedirectResponse => to_route('login'));

Route::middleware('guest')->group(function (): void {
    Route::get('/', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('sign-in', [AuthenticatedSessionController::class, 'store'])->name('sign-in.store');
    Route::get('password-setup/{token}', [PasswordSetupController::class, 'create'])->name('password.reset');
    Route::post('password-setup', [PasswordSetupController::class, 'store'])->middleware('throttle:10,1')->name('password.setup');
});
