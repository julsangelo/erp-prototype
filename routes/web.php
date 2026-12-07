<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordSetupController;
use App\Http\Controllers\Inventory\InventorySettingsController;
use App\Http\Controllers\Inventory\ItemController;
use App\Http\Controllers\Inventory\MovementController;
use App\Http\Controllers\Inventory\OverviewController;
use App\Http\Controllers\Inventory\StockController;
use App\Http\Controllers\Inventory\StockDocumentController;
use App\Http\Controllers\Manufacturing\BomController;
use App\Http\Controllers\Manufacturing\ProductionOrderController;
use App\Http\Controllers\Manufacturing\WorkCenterController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

Route::middleware('auth')->group(function (): void {
    Route::get('home', function (): Response|RedirectResponse {
        if (Gate::allows('inventory.items.view')) {
            return to_route('inventory.overview');
        }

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

    Route::get('inventory', OverviewController::class)->name('inventory.overview');
    Route::get('inventory/stock', [StockController::class, 'index'])->name('inventory.stock.index');
    Route::get('inventory/movements', [MovementController::class, 'index'])->name('inventory.movements.index');

    Route::get('inventory/items', [ItemController::class, 'index'])->name('inventory.items.index');
    Route::get('inventory/items/create', [ItemController::class, 'create'])->name('inventory.items.create');
    Route::post('inventory/items', [ItemController::class, 'store'])->name('inventory.items.store');
    Route::get('inventory/items/{item}', [ItemController::class, 'show'])->name('inventory.items.show');
    Route::put('inventory/items/{item}', [ItemController::class, 'update'])->name('inventory.items.update');
    Route::post('inventory/items/{item}/archive', [ItemController::class, 'archive'])->name('inventory.items.archive');

    Route::get('inventory/documents', [StockDocumentController::class, 'index'])->name('inventory.documents.index');
    Route::get('inventory/documents/create', [StockDocumentController::class, 'create'])->name('inventory.documents.create');
    Route::post('inventory/documents', [StockDocumentController::class, 'store'])->name('inventory.documents.store');
    Route::get('inventory/documents/{document}', [StockDocumentController::class, 'show'])->name('inventory.documents.show');
    Route::put('inventory/documents/{document}', [StockDocumentController::class, 'update'])->name('inventory.documents.update');

    foreach (['submit', 'approve', 'post', 'cancel', 'reverse', 'receive'] as $action) {
        Route::post("inventory/documents/{document}/{$action}", [StockDocumentController::class, $action])->name("inventory.documents.{$action}");
    }

    // Phase 3 – manufacturing. Every route answers 404 while the feature is off; controllers check the keys.
    Route::middleware('feature:manufacturing')->prefix('manufacturing')->name('manufacturing.')->group(function (): void {
        Route::get('boms', [BomController::class, 'index'])->name('boms.index');
        Route::get('boms/create', [BomController::class, 'create'])->name('boms.create');
        Route::post('boms', [BomController::class, 'store'])->name('boms.store');
        Route::get('boms/{bom}', [BomController::class, 'show'])->name('boms.show');
        Route::put('boms/{bom}', [BomController::class, 'update'])->name('boms.update');
        Route::post('boms/{bom}/new-version', [BomController::class, 'newVersion'])->name('boms.new-version');
        Route::post('boms/{bom}/activate', [BomController::class, 'activate'])->name('boms.activate');

        Route::get('orders', [ProductionOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/create', [ProductionOrderController::class, 'create'])->name('orders.create');
        Route::post('orders', [ProductionOrderController::class, 'store'])->name('orders.store');
        Route::get('orders/{order}', [ProductionOrderController::class, 'show'])->name('orders.show');

        foreach (['release' => 'release', 'issue' => 'issue', 'output' => 'output', 'return' => 'returnMaterial', 'hours' => 'hours', 'close' => 'close', 'cancel' => 'cancel'] as $action => $method) {
            Route::post("orders/{order}/{$action}", [ProductionOrderController::class, $method])->name("orders.{$action}");
        }

        Route::get('work-centers', [WorkCenterController::class, 'index'])->name('work-centers.index');
        Route::post('work-centers', [WorkCenterController::class, 'store'])->name('work-centers.store');
        Route::put('work-centers/{workCenter}', [WorkCenterController::class, 'update'])->name('work-centers.update');
    });

    Route::middleware('can:inventory.settings.manage')->group(function (): void {
        Route::get('settings/inventory', [InventorySettingsController::class, 'edit'])->name('inventory.settings.edit');
        Route::put('settings/inventory', [InventorySettingsController::class, 'update'])->name('inventory.settings.update');
    });
});

Route::get('login', fn (): RedirectResponse => to_route('login'));
Route::get('sign-in', fn (): RedirectResponse => to_route('login'));

Route::middleware('guest')->group(function (): void {
    Route::get('/', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('sign-in', [AuthenticatedSessionController::class, 'store'])->name('sign-in.store');
    Route::get('password-setup/{token}', [PasswordSetupController::class, 'create'])->name('password.reset');
    Route::post('password-setup', [PasswordSetupController::class, 'store'])->middleware('throttle:10,1')->name('password.setup');
});
