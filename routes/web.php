<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordSetupController;
use App\Http\Controllers\Inventory\InventorySettingsController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

Route::middleware('auth')->group(function (): void {
    Route::get('home', function (): Response|RedirectResponse {
        if (Gate::allows('users.manage')) {
            return to_route('users.index');
        }

        if (Gate::allows('inventory.settings.manage')) {
            return to_route('inventory.settings.edit');
        }

        return Inertia::render('welcome');
    })->name('home');
    Route::post('users/{user}/password-setup', [UserController::class, 'resendSetupLink'])->name('users.resend-setup');
    Route::resource('users', UserController::class);

    Route::get('settings/roles', [RoleController::class, 'index'])->name('roles.index');
    Route::get('settings/roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
    Route::put('settings/roles/{role}', [RoleController::class, 'update'])->name('roles.update');

    Route::get('settings/activity', [ActivityLogController::class, 'index'])->name('activity.index');
    Route::get('settings/activity/export', [ActivityLogController::class, 'export'])->name('activity.export');

    Route::middleware('can:inventory.settings.manage')->group(function (): void {
        Route::get('settings/inventory', [InventorySettingsController::class, 'edit'])->name('inventory.settings.edit');
        Route::put('settings/inventory', [InventorySettingsController::class, 'update'])->name('inventory.settings.update');
    });

    require __DIR__.'/purchasing.php';
});

Route::get('login', fn (): RedirectResponse => to_route('login'));
Route::get('sign-in', fn (): RedirectResponse => to_route('login'));

Route::middleware('guest')->group(function (): void {
    Route::get('/', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('sign-in', [AuthenticatedSessionController::class, 'store'])->name('sign-in.store');
    Route::get('password-setup/{token}', [PasswordSetupController::class, 'create'])->name('password.reset');
    Route::post('password-setup', [PasswordSetupController::class, 'store'])->middleware('throttle:10,1')->name('password.setup');
});
