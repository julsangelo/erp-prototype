<?php

use App\Http\Controllers\Purchasing\ApprovalController;
use App\Http\Controllers\Purchasing\ApprovalRuleController;
use App\Http\Controllers\Purchasing\BlanketAgreementController;
use App\Http\Controllers\Purchasing\DebitMemoController;
use App\Http\Controllers\Purchasing\DropshipController;
use App\Http\Controllers\Purchasing\LandedCostController;
use App\Http\Controllers\Purchasing\MatchingExceptionController;
use App\Http\Controllers\Purchasing\PurchaseOrderController;
use App\Http\Controllers\Purchasing\PurchaseRequestController;
use App\Http\Controllers\Purchasing\PurchasingSettingsController;
use App\Http\Controllers\Purchasing\ReceivingController;
use App\Http\Controllers\Purchasing\RfqController;
use App\Http\Controllers\Purchasing\SubcontractController;
use App\Http\Controllers\Purchasing\SupplierController;
use App\Http\Controllers\Purchasing\SupplierInvoiceController;
use App\Http\Controllers\Purchasing\SupplierPriceController;
use App\Http\Controllers\Purchasing\VendorReturnController;
use App\Http\Controllers\Settings\DepartmentController;
use Illuminate\Support\Facades\Route;

/*
| Purchasing routes, loaded inside the `auth` group of routes/web.php.
| Every action authorizes a permission key itself (Gate::authorize or a FormRequest).
*/

Route::get('settings/purchasing', [PurchasingSettingsController::class, 'edit'])->name('purchasing.settings.edit');
Route::put('settings/purchasing', [PurchasingSettingsController::class, 'update'])->name('purchasing.settings.update');
Route::put('settings/purchasing/approval-rules', [ApprovalRuleController::class, 'update'])->name('purchasing.approval-rules.update');
// Settings > Departments (shared by every module; replaces the old purchasing.departments.* routes).
Route::get('settings/departments', [DepartmentController::class, 'index'])->name('settings.departments.index');
Route::post('settings/departments', [DepartmentController::class, 'store'])->name('settings.departments.store');
Route::put('settings/departments/{department}', [DepartmentController::class, 'update'])->name('settings.departments.update');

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
Route::get('purchasing/orders/{order}/receive', [ReceivingController::class, 'create'])->name('purchasing.orders.receive.create');
Route::post('purchasing/orders/{order}/receive', [ReceivingController::class, 'store'])->name('purchasing.orders.receive.store');
Route::post('purchasing/orders/{order}/receipts/{document}/request-approval', [ReceivingController::class, 'requestApproval'])->name('purchasing.orders.receipts.request-approval');
Route::post('purchasing/orders/{order}/deliveries', [ReceivingController::class, 'confirmDelivery'])->name('purchasing.orders.deliveries.store');
Route::post('purchasing/orders/{order}/acceptances', [ReceivingController::class, 'acceptService'])->name('purchasing.orders.acceptances.store');
Route::post('purchasing/orders/{order}/close', [ReceivingController::class, 'close'])->name('purchasing.orders.close');
Route::resource('purchasing/orders', PurchaseOrderController::class)
    ->except('destroy')
    ->names('purchasing.orders')
    ->parameters(['orders' => 'order']);
Route::post('purchasing/suppliers/{supplier}/prices', [SupplierPriceController::class, 'store'])->name('purchasing.suppliers.prices.store');
Route::put('purchasing/supplier-prices/{price}', [SupplierPriceController::class, 'update'])->name('purchasing.supplier-prices.update');
Route::post('purchasing/supplier-prices/{price}/archive', [SupplierPriceController::class, 'archive'])->name('purchasing.supplier-prices.archive');

Route::post('purchasing/requests/{purchaseRequest}/submit', [PurchaseRequestController::class, 'submit'])->name('purchasing.requests.submit');
Route::post('purchasing/requests/{purchaseRequest}/cancel', [PurchaseRequestController::class, 'cancel'])->name('purchasing.requests.cancel');
Route::resource('purchasing/requests', PurchaseRequestController::class)
    ->only(['index', 'create', 'store', 'show', 'update'])
    ->names('purchasing.requests')
    ->parameters(['requests' => 'purchaseRequest']);

Route::get('purchasing/invoices/export-ewt', [SupplierInvoiceController::class, 'exportEwt'])->name('purchasing.invoices.export-ewt');
Route::post('purchasing/invoices/{invoice}/match', [SupplierInvoiceController::class, 'match'])->name('purchasing.invoices.match');
Route::post('purchasing/invoices/{invoice}/hold', [SupplierInvoiceController::class, 'hold'])->name('purchasing.invoices.hold');
Route::post('purchasing/invoices/{invoice}/request-credit-memo', [SupplierInvoiceController::class, 'requestCreditMemo'])->name('purchasing.invoices.request-credit-memo');
Route::post('purchasing/invoices/{invoice}/accept-difference', [SupplierInvoiceController::class, 'acceptDifference'])->name('purchasing.invoices.accept-difference');
Route::post('purchasing/invoices/{invoice}/debit-memo', [SupplierInvoiceController::class, 'debitMemo'])->name('purchasing.invoices.debit-memo');
Route::post('purchasing/invoices/{invoice}/post', [SupplierInvoiceController::class, 'post'])->name('purchasing.invoices.post');
Route::post('purchasing/invoices/{invoice}/cancel', [SupplierInvoiceController::class, 'cancel'])->name('purchasing.invoices.cancel');
Route::post('purchasing/invoices/{invoice}/void', [SupplierInvoiceController::class, 'voidInvoice'])->name('purchasing.invoices.void');
Route::resource('purchasing/invoices', SupplierInvoiceController::class)
    ->except('destroy')
    ->names('purchasing.invoices')
    ->parameters(['invoices' => 'invoice']);
Route::get('purchasing/exceptions', [MatchingExceptionController::class, 'index'])->name('purchasing.exceptions.index');
Route::get('purchasing/debit-memos', [DebitMemoController::class, 'index'])->name('purchasing.debit-memos.index');
Route::get('purchasing/debit-memos/{debitMemo}', [DebitMemoController::class, 'show'])->name('purchasing.debit-memos.show');
Route::post('purchasing/debit-memos/{debitMemo}/post', [DebitMemoController::class, 'post'])->name('purchasing.debit-memos.post');

Route::get('purchasing/returns', [VendorReturnController::class, 'index'])->name('purchasing.returns.index');
Route::get('purchasing/orders/{order}/returns/create', [VendorReturnController::class, 'create'])->name('purchasing.returns.create');
Route::post('purchasing/orders/{order}/returns', [VendorReturnController::class, 'store'])->name('purchasing.returns.store');
Route::get('purchasing/returns/{vendorReturn}', [VendorReturnController::class, 'show'])->name('purchasing.returns.show');
Route::post('purchasing/returns/{vendorReturn}/submit', [VendorReturnController::class, 'submit'])->name('purchasing.returns.submit');
Route::post('purchasing/returns/{vendorReturn}/ship', [VendorReturnController::class, 'ship'])->name('purchasing.returns.ship');
Route::post('purchasing/returns/{vendorReturn}/cancel', [VendorReturnController::class, 'cancel'])->name('purchasing.returns.cancel');
Route::post('purchasing/returns/{vendorReturn}/refunded', [VendorReturnController::class, 'refunded'])->name('purchasing.returns.refunded');

Route::get('purchasing/rfqs/{rfq}/compare', [RfqController::class, 'compare'])->name('purchasing.rfqs.compare');
Route::get('purchasing/rfqs/{rfq}/export', [RfqController::class, 'export'])->name('purchasing.rfqs.export');
Route::post('purchasing/rfqs/{rfq}/send', [RfqController::class, 'send'])->name('purchasing.rfqs.send');
Route::post('purchasing/rfqs/{rfq}/quotes/{quote}/reply', [RfqController::class, 'reply'])->name('purchasing.rfqs.reply');
Route::post('purchasing/rfqs/{rfq}/quotes/{quote}/decline', [RfqController::class, 'decline'])->name('purchasing.rfqs.decline');
Route::post('purchasing/rfqs/{rfq}/close', [RfqController::class, 'close'])->name('purchasing.rfqs.close');
Route::post('purchasing/rfqs/{rfq}/award', [RfqController::class, 'award'])->name('purchasing.rfqs.award');
Route::post('purchasing/rfqs/{rfq}/cancel', [RfqController::class, 'cancel'])->name('purchasing.rfqs.cancel');
Route::resource('purchasing/rfqs', RfqController::class)
    ->except('destroy')
    ->names('purchasing.rfqs')
    ->parameters(['rfqs' => 'rfq']);

Route::post('purchasing/agreements/{agreement}/activate', [BlanketAgreementController::class, 'activate'])->name('purchasing.agreements.activate');
Route::post('purchasing/agreements/{agreement}/close', [BlanketAgreementController::class, 'close'])->name('purchasing.agreements.close');
Route::resource('purchasing/agreements', BlanketAgreementController::class)
    ->except('destroy')
    ->names('purchasing.agreements')
    ->parameters(['agreements' => 'agreement']);
Route::post('purchasing/landed-costs/{landedCost}/post', [LandedCostController::class, 'post'])->name('purchasing.landed-costs.post');
Route::post('purchasing/landed-costs/{landedCost}/cancel', [LandedCostController::class, 'cancel'])->name('purchasing.landed-costs.cancel');
Route::resource('purchasing/landed-costs', LandedCostController::class)
    ->except('destroy')
    ->names('purchasing.landed-costs')
    ->parameters(['landed-costs' => 'landedCost']);

Route::get('purchasing/orders/{order}/dropship-deliveries/create', [DropshipController::class, 'create'])->name('purchasing.orders.dropship.create');
Route::post('purchasing/orders/{order}/dropship-deliveries', [DropshipController::class, 'store'])->name('purchasing.orders.dropship.store');
Route::get('purchasing/dropship-deliveries', [DropshipController::class, 'index'])->name('purchasing.dropship.index');
Route::get('purchasing/dropship-deliveries/export', [DropshipController::class, 'export'])->name('purchasing.dropship.export');
Route::get('purchasing/dropship-deliveries/{dropshipConfirmation}/photo', [DropshipController::class, 'photo'])->name('purchasing.dropship.photo');
Route::post('purchasing/dropship-deliveries/{dropshipConfirmation}/billed', [DropshipController::class, 'markBilled'])->name('purchasing.dropship.billed');
// Subcontracting (refused with the toggle off).
Route::get('purchasing/subcontractors', [SubcontractController::class, 'index'])->name('purchasing.subcontractors.index');
Route::post('purchasing/orders/{order}/subcontract/send', [SubcontractController::class, 'sendComponents'])->name('purchasing.orders.subcontract.send-components');
Route::post('purchasing/orders/{order}/subcontract/return', [SubcontractController::class, 'returnComponents'])->name('purchasing.orders.subcontract.return-components');
Route::post('purchasing/orders/{order}/subcontract/write-off', [SubcontractController::class, 'writeOff'])->name('purchasing.orders.subcontract.write-off');
Route::post('purchasing/orders/{order}/subcontract/receive', [SubcontractController::class, 'receive'])->name('purchasing.orders.subcontract.receive');
