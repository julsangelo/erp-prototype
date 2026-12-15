<?php

use App\Http\Controllers\Accounting\AccountingSettingsController;
use App\Http\Controllers\Accounting\AccountMappingController;
use App\Http\Controllers\Accounting\ChartOfAccountsController;
use App\Http\Controllers\Accounting\FinancialStatementsController;
use App\Http\Controllers\Accounting\GeneralLedgerController;
use App\Http\Controllers\Accounting\ManualJournalController;
use App\Http\Controllers\Accounting\OpeningBalanceController;
use App\Http\Controllers\Accounting\TrialBalanceController;
use Illuminate\Support\Facades\Route;

/*
| Accounting routes (chart of accounts, account mapping, accounting settings), loaded inside the `auth` group of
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

Route::get('accounting/general-ledger', [GeneralLedgerController::class, 'index'])->name('accounting.general-ledger.index');
Route::get('accounting/trial-balance', [TrialBalanceController::class, 'index'])->name('accounting.trial-balance.index');
Route::get('accounting/opening-balances', [OpeningBalanceController::class, 'index'])->name('accounting.opening-balances.index');
Route::post('accounting/opening-balances', [OpeningBalanceController::class, 'store'])->name('accounting.opening-balances.store');
Route::get('accounting/manual-journals', [ManualJournalController::class, 'index'])->name('accounting.manual-journals.index');
Route::post('accounting/manual-journals', [ManualJournalController::class, 'store'])->name('accounting.manual-journals.store');
Route::get('accounting/financial-statements', [FinancialStatementsController::class, 'index'])->name('accounting.financial-statements.index');
Route::post('accounting/financial-statements/year-end-close', [FinancialStatementsController::class, 'close'])->name('accounting.financial-statements.close');
