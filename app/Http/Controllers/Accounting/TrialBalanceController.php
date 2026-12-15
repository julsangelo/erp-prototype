<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\LedgerReports;
use App\Http\Controllers\Controller;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TrialBalanceController extends Controller
{
    public function index(Request $request, LedgerReports $reports): Response
    {
        Gate::authorize('accounting.ledger.view');
        $value = $request->query('as_of');
        $asOf = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && CarbonImmutable::hasFormat($value, 'Y-m-d')
            ? CarbonImmutable::parse($value)->toDateString()
            : CarbonImmutable::today()->toDateString();
        $rows = $reports->trialBalance($asOf);
        $debits = array_reduce($rows, fn ($sum, array $row) => $sum->plus($row['debit_balance']), BigDecimal::zero());
        $credits = array_reduce($rows, fn ($sum, array $row) => $sum->plus($row['credit_balance']), BigDecimal::zero());

        return Inertia::render('accounting/trial-balance/index', [
            'asOf' => $asOf,
            'rows' => array_map(fn (array $row): array => [
                'code' => $row['account']->code,
                'name' => $row['account']->name,
                'type' => $row['account']->type->label(),
                'debit' => (string) $row['debit_balance'],
                'credit' => (string) $row['credit_balance'],
            ], $rows),
            'totals' => ['debit' => (string) $debits, 'credit' => (string) $credits],
            'closedUntil' => AccountingSetting::current()->books_closed_until?->toDateString(),
            'accountCount' => GlAccount::query()->where('company_id', Company::current()->id)->where('is_header', false)->count(),
        ]);
    }
}
