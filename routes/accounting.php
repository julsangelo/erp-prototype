<?php

use App\Http\Controllers\Accounting\AccountingSettingsController;
use App\Http\Controllers\Accounting\AccountMappingController;
use App\Http\Controllers\Accounting\BankAccountController;
use App\Http\Controllers\Accounting\ChartOfAccountsController;
use App\Http\Controllers\Accounting\GeneralLedgerController;
use App\Http\Controllers\Accounting\OpeningBalanceController;
use App\Http\Controllers\Accounting\TrialBalanceController;
use Illuminate\Support\Facades\Route;

/*
| Accounting routes (chart of accounts, account mapping, general ledger, trial balance, GL opening balances,
| accounting settings and bank accounts), loaded inside the `auth` group of
| routes/web.php. Every action authorizes a permission key itself.
*/

Route::get('accounting/chart-of-accounts', [ChartOfAccountsController::class, 'index'])->name('accounting.accounts.index');
Route::post('accounting/chart-of-accounts', [ChartOfAccountsController::class, 'store'])->name('accounting.accounts.store');
Route::post('accounting/chart-of-accounts/load-default', [ChartOfAccountsController::class, 'loadDefault'])->name('accounting.accounts.load-default');
Route::put('accounting/chart-of-accounts/{account}', [ChartOfAccountsController::class, 'update'])->name('accounting.accounts.update');
Route::post('accounting/chart-of-accounts/{account}/review', [ChartOfAccountsController::class, 'review'])->name('accounting.accounts.review');
Route::post('accounting/chart-of-accounts/{account}/archive', [ChartOfAccountsController::class, 'archive'])->name('accounting.accounts.archive');

Route::get('accounting/account-mapping', [AccountMappingController::class, 'index'])->name('accounting.mapping.index');
Route::put('accounting/account-mapping', [AccountMappingController::class, 'update'])->name('accounting.mapping.update');
Route::post('accounting/account-mapping/review/dismiss', [AccountMappingController::class, 'dismissReview'])->name('accounting.mapping.dismiss-review');

Route::get('settings/accounting', [AccountingSettingsController::class, 'edit'])->name('accounting.settings.edit');
Route::put('settings/accounting', [AccountingSettingsController::class, 'update'])->name('accounting.settings.update');
Route::post('settings/accounting/bank-accounts', [BankAccountController::class, 'store'])->name('accounting.bank-accounts.store');
Route::put('settings/accounting/bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])->name('accounting.bank-accounts.update');

Route::get('accounting/general-ledger', [GeneralLedgerController::class, 'index'])->name('accounting.ledger.index');
Route::get('accounting/general-ledger/export', [GeneralLedgerController::class, 'export'])->name('accounting.ledger.export-xlsx');
Route::get('accounting/trial-balance', [TrialBalanceController::class, 'index'])->name('accounting.trial-balance.index');
Route::get('accounting/trial-balance/export', [TrialBalanceController::class, 'export'])->name('accounting.trial-balance.export-xlsx');

Route::get('accounting/opening-balances', [OpeningBalanceController::class, 'index'])->name('accounting.opening-balances.index');
Route::post('accounting/opening-balances', [OpeningBalanceController::class, 'store'])->name('accounting.opening-balances.store');
Route::put('accounting/opening-balances/{journal}', [OpeningBalanceController::class, 'update'])->name('accounting.opening-balances.update');
Route::delete('accounting/opening-balances/{journal}', [OpeningBalanceController::class, 'destroy'])->name('accounting.opening-balances.destroy');
Route::post('accounting/opening-balances/{journal}/post', [OpeningBalanceController::class, 'post'])->name('accounting.opening-balances.post');
