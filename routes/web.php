<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordSetupController;
use App\Http\Controllers\Inventory\ApprovalController;
use App\Http\Controllers\Inventory\CostVarianceController;
use App\Http\Controllers\Inventory\InventorySettingsController;
use App\Http\Controllers\Inventory\ItemCategoryController;
use App\Http\Controllers\Inventory\ItemController;
use App\Http\Controllers\Inventory\ItemFamilyController;
use App\Http\Controllers\Inventory\JournalEntryController;
use App\Http\Controllers\Inventory\LocationController;
use App\Http\Controllers\Inventory\LotController;
use App\Http\Controllers\Inventory\MovementController;
use App\Http\Controllers\Inventory\OpeningBalanceController;
use App\Http\Controllers\Inventory\OverviewController;
use App\Http\Controllers\Inventory\QualityHoldController;
use App\Http\Controllers\Inventory\ReasonCodeController;
use App\Http\Controllers\Inventory\RecostJobController;
use App\Http\Controllers\Inventory\ReplenishmentController;
use App\Http\Controllers\Inventory\ReportController;
use App\Http\Controllers\Inventory\StockController;
use App\Http\Controllers\Inventory\StockCountController;
use App\Http\Controllers\Inventory\StockDocumentController;
use App\Http\Controllers\Inventory\UomController;
use App\Http\Controllers\Inventory\WarehouseController;
use App\Http\Controllers\Manufacturing\BomController;
use App\Http\Controllers\Manufacturing\MaterialPlanningController;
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

        if (Gate::allows('hr.overview.view')) {
            return to_route('hr.overview');
        }

        if (Gate::allows('hr.audit.view')) {
            return to_route('activity.index', ['module' => 'hr']);
        }

        if (Gate::allows('hr.payroll.audit.view')) {
            return to_route('activity.index', ['module' => 'payroll']);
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

    Route::get('inventory/counts', [StockCountController::class, 'index'])->name('inventory.counts.index');
    Route::get('inventory/counts/create', [StockCountController::class, 'create'])->name('inventory.counts.create');
    Route::post('inventory/counts', [StockCountController::class, 'store'])->name('inventory.counts.store');
    Route::get('inventory/counts/{count}', [StockCountController::class, 'show'])->name('inventory.counts.show');

    foreach (['start', 'save', 'submit', 'approve', 'reject', 'cancel'] as $action) {
        Route::post("inventory/counts/{count}/{$action}", [StockCountController::class, $action])->name("inventory.counts.{$action}");
    }

    Route::get('inventory/approvals', [ApprovalController::class, 'index'])->name('inventory.approvals.index');
    Route::post('inventory/approvals/{document}/approve', [ApprovalController::class, 'approve'])->name('inventory.approvals.approve');
    Route::post('inventory/approvals/{document}/reject', [ApprovalController::class, 'reject'])->name('inventory.approvals.reject');

    Route::get('inventory/lots', [LotController::class, 'index'])->name('inventory.lots.index');
    Route::get('inventory/lots/{lot}/trace', [LotController::class, 'trace'])->name('inventory.lots.trace');
    Route::post('inventory/lots/{lot}/recall', [LotController::class, 'recall'])->name('inventory.lots.recall');

    Route::get('inventory/quality-hold', [QualityHoldController::class, 'index'])->name('inventory.qc.index');
    Route::put('inventory/quality-hold/{lot}/tests', [QualityHoldController::class, 'tests'])->name('inventory.qc.tests');
    Route::post('inventory/quality-hold/{lot}/release', [QualityHoldController::class, 'release'])->name('inventory.qc.release');

    Route::get('inventory/replenishment', [ReplenishmentController::class, 'index'])->name('inventory.replenishment.index');
    Route::post('inventory/replenishment/purchase-request', [ReplenishmentController::class, 'purchaseRequest'])->name('inventory.replenishment.purchase-request');
    Route::post('inventory/replenishment/production-orders', [ReplenishmentController::class, 'productionOrders'])->name('inventory.replenishment.production-orders');

    Route::get('reports/stock-valuation', [ReportController::class, 'valuation'])->name('inventory.reports.valuation');
    Route::post('reports/stock-valuation/write-down', [ReportController::class, 'writeDown'])->name('inventory.reports.write-down');
    Route::get('reports/bir-inventory-list', [ReportController::class, 'bir'])->name('inventory.reports.bir');
    Route::get('reports/bir-inventory-list/export', [ReportController::class, 'birExport'])->name('inventory.reports.bir-export');
    Route::get('reports/bir-inventory-list/declaration', [ReportController::class, 'birDeclaration'])->name('inventory.reports.bir-declaration');
    Route::get('reports/inventory-book', [ReportController::class, 'book'])->name('inventory.reports.book');
    Route::get('reports/inventory-book/export', [ReportController::class, 'bookExport'])->name('inventory.reports.book-export');

    // Phase 4C - variant families. Every route answers 404 while the feature is off; controllers check the keys.
    Route::middleware('feature:variants')->prefix('inventory/families')->name('inventory.families.')->group(function (): void {
        Route::get('/', [ItemFamilyController::class, 'index'])->name('index');
        Route::post('/', [ItemFamilyController::class, 'store'])->name('store');
        Route::get('{family}', [ItemFamilyController::class, 'show'])->name('show');
        Route::put('{family}', [ItemFamilyController::class, 'update'])->name('update');
        Route::post('{family}/attributes', [ItemFamilyController::class, 'storeAttribute'])->name('attributes.store');
        Route::post('{family}/attributes/{attribute}/values', [ItemFamilyController::class, 'storeValue'])->name('attributes.values.store');
        Route::post('{family}/variants', [ItemFamilyController::class, 'storeVariants'])->name('variants.store');
    });

    Route::get('reports/cost-variance', [CostVarianceController::class, 'index'])->name('inventory.reports.cost-variance');
    Route::get('reports/cost-variance/export', [CostVarianceController::class, 'export'])->name('inventory.reports.cost-variance-export');

    // Recost jobs (RC-1: log, manual job and preview only; nothing is posted). Controller checks the keys.
    Route::get('accounting/recost-jobs', [RecostJobController::class, 'index'])->name('accounting.recost.index');
    Route::get('accounting/recost-jobs/create', [RecostJobController::class, 'create'])->name('accounting.recost.create');
    Route::post('accounting/recost-jobs', [RecostJobController::class, 'store'])->name('accounting.recost.store');
    Route::get('accounting/recost-jobs/{job}', [RecostJobController::class, 'show'])->name('accounting.recost.show');
    Route::post('accounting/recost-jobs/{job}/refresh', [RecostJobController::class, 'refresh'])->name('accounting.recost.refresh');
    Route::post('accounting/recost-jobs/{job}/post', [RecostJobController::class, 'post'])->name('accounting.recost.post');
    Route::post('accounting/recost-jobs/{job}/discard', [RecostJobController::class, 'discard'])->name('accounting.recost.discard');

    // Phase 4A – journal entries hand-off to accounting (CSV export or GL posting).
    Route::get('reports/journal-entries', [JournalEntryController::class, 'index'])->name('accounting.journals.index');
    Route::post('reports/journal-entries/post-to-gl', [JournalEntryController::class, 'post'])->name('accounting.journals.post-to-gl');
    Route::post('reports/journal-entries/export', [JournalEntryController::class, 'export'])->name('accounting.journals.export-csv');
    Route::get('reports/journal-entries/batches/{batch}', [JournalEntryController::class, 'download'])->name('accounting.journals.batches.download');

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

        // Phase 4B – material planning (MRP-lite).
        Route::get('planning', [MaterialPlanningController::class, 'index'])->name('planning.index');
        Route::post('planning/run', [MaterialPlanningController::class, 'run'])->name('planning.run');
        Route::post('planning/firm', [MaterialPlanningController::class, 'firm'])->name('planning.firm');
        Route::put('planning/forecasts', [MaterialPlanningController::class, 'updateForecast'])->name('planning.forecasts.update');
        Route::put('planning/items/{item}', [MaterialPlanningController::class, 'updateItem'])->name('planning.items.update');
    });

    Route::middleware('can:inventory.settings.manage')->group(function (): void {
        Route::get('settings/inventory', [InventorySettingsController::class, 'edit'])->name('inventory.settings.edit');
        Route::put('settings/inventory', [InventorySettingsController::class, 'update'])->name('inventory.settings.update');

        Route::get('settings/inventory/warehouses', [WarehouseController::class, 'index'])->name('inventory.warehouses.index');
        Route::post('settings/inventory/warehouses', [WarehouseController::class, 'store'])->name('inventory.warehouses.store');
        Route::put('settings/inventory/warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('inventory.warehouses.update');
        Route::post('settings/inventory/locations', [LocationController::class, 'store'])->name('inventory.locations.store');
        Route::put('settings/inventory/locations/{location}', [LocationController::class, 'update'])->name('inventory.locations.update');
        Route::post('settings/inventory/locations/{location}/deactivate', [LocationController::class, 'deactivate'])->name('inventory.locations.deactivate');

        Route::get('settings/inventory/uoms', [UomController::class, 'index'])->name('inventory.uoms.index');
        Route::post('settings/inventory/uoms', [UomController::class, 'store'])->name('inventory.uoms.store');
        Route::put('settings/inventory/uoms/{uom}', [UomController::class, 'update'])->name('inventory.uoms.update');
        Route::post('settings/inventory/conversions', [UomController::class, 'storeConversion'])->name('inventory.conversions.store');
        Route::put('settings/inventory/conversions/{conversion}', [UomController::class, 'updateConversion'])->name('inventory.conversions.update');

        Route::get('settings/inventory/categories', [ItemCategoryController::class, 'index'])->name('inventory.categories.index');
        Route::post('settings/inventory/categories', [ItemCategoryController::class, 'store'])->name('inventory.categories.store');
        Route::put('settings/inventory/categories/{category}', [ItemCategoryController::class, 'update'])->name('inventory.categories.update');

        Route::get('settings/inventory/reason-codes', [ReasonCodeController::class, 'index'])->name('inventory.reason-codes.index');
        Route::post('settings/inventory/reason-codes', [ReasonCodeController::class, 'store'])->name('inventory.reason-codes.store');
        Route::put('settings/inventory/reason-codes/{reasonCode}', [ReasonCodeController::class, 'update'])->name('inventory.reason-codes.update');

        Route::get('settings/inventory/opening-balances', [OpeningBalanceController::class, 'index'])->name('inventory.opening-balances.index');
        Route::get('settings/inventory/opening-balances/template', [OpeningBalanceController::class, 'template'])->name('inventory.opening-balances.template');
        Route::post('settings/inventory/opening-balances', [OpeningBalanceController::class, 'upload'])->name('inventory.opening-balances.upload');
        Route::get('settings/inventory/opening-balances/{import}', [OpeningBalanceController::class, 'show'])->name('inventory.opening-balances.show');
        Route::get('settings/inventory/opening-balances/{import}/errors', [OpeningBalanceController::class, 'errors'])->name('inventory.opening-balances.errors');
        Route::post('settings/inventory/opening-balances/{import}/post', [OpeningBalanceController::class, 'post'])->name('inventory.opening-balances.post');
    });

    require __DIR__.'/purchasing.php';
    require __DIR__.'/hr.php';
    require __DIR__.'/accounting.php';
});

Route::get('login', fn (): RedirectResponse => to_route('login'));
Route::get('sign-in', fn (): RedirectResponse => to_route('login'));

Route::middleware('guest')->group(function (): void {
    Route::get('/', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('sign-in', [AuthenticatedSessionController::class, 'store'])->name('sign-in.store');
    Route::get('password-setup/{token}', [PasswordSetupController::class, 'create'])->name('password.reset');
    Route::post('password-setup', [PasswordSetupController::class, 'store'])->middleware('throttle:10,1')->name('password.setup');
});
