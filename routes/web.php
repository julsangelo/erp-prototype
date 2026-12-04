<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::inertia('home', 'welcome')->middleware('auth')->name('home');

Route::get('login', fn (): RedirectResponse => to_route('login'));
Route::get('sign-in', fn (): RedirectResponse => to_route('login'));

Route::middleware('guest')->group(function (): void {
    Route::get('/', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('sign-in', [AuthenticatedSessionController::class, 'store'])->name('sign-in.store');
});
