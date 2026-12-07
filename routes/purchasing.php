<?php

use App\Http\Controllers\Purchasing\ApprovalController;
use App\Http\Controllers\Purchasing\ApprovalRuleController;
use App\Http\Controllers\Purchasing\DepartmentController;
use App\Http\Controllers\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Purchasing\PurchasingSettingsController;
use App\Http\Controllers\Purchasing\SupplierController;
use Illuminate\Support\Facades\Route;

/*
| Purchasing routes, loaded inside the `auth` group of routes/web.php.
| Every action authorizes a permission key itself (Gate::authorize or a FormRequest).
*/

Route::get('settings/purchasing', [PurchasingSettingsController::class, 'edit'])->name('purchasing.settings.edit');
Route::put('settings/purchasing', [PurchasingSettingsController::class, 'update'])->name('purchasing.settings.update');
Route::put('settings/purchasing/approval-rules', [ApprovalRuleController::class, 'update'])->name('purchasing.approval-rules.update');
Route::post('settings/purchasing/departments', [DepartmentController::class, 'store'])->name('purchasing.departments.store');
Route::put('settings/purchasing/departments/{department}', [DepartmentController::class, 'update'])->name('purchasing.departments.update');

Route::post('purchasing/suppliers/{supplier}/archive', [SupplierController::class, 'archive'])->name('purchasing.suppliers.archive');
Route::resource('purchasing/suppliers', SupplierController::class)
    ->except('destroy')
    ->names('purchasing.suppliers')
    ->parameters(['suppliers' => 'supplier']);

Route::get('purchasing/approvals', [ApprovalController::class, 'index'])->name('purchasing.approvals.index');
Route::post('purchasing/approvals/{step}/approve', [ApprovalController::class, 'approve'])->name('purchasing.approvals.approve');
Route::post('purchasing/approvals/{step}/reject', [ApprovalController::class, 'reject'])->name('purchasing.approvals.reject');

Route::get('purchasing/orders/export', [PurchaseOrderController::class, 'export'])->name('purchasing.orders.export');
Route::post('purchasing/orders/{order}/submit', [PurchaseOrderController::class, 'submit'])->name('purchasing.orders.submit');
Route::post('purchasing/orders/{order}/send', [PurchaseOrderController::class, 'send'])->name('purchasing.orders.send');
Route::post('purchasing/orders/{order}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchasing.orders.cancel');
Route::post('purchasing/orders/{order}/amend', [PurchaseOrderController::class, 'amend'])->name('purchasing.orders.amend');
Route::resource('purchasing/orders', PurchaseOrderController::class)
    ->except('destroy')
    ->names('purchasing.orders')
    ->parameters(['orders' => 'order']);
