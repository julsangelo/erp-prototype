<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\BankAccounts;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Settings › Accounting settings › Bank accounts (accounting.settings.manage): add, edit, archive or reactivate a
 * bank account and pick the default one. Each posts to its own postable asset account under 1010 Cash in bank.
 */
class BankAccountController extends Controller
{
    public function __construct(private readonly BankAccounts $banks) {}

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.settings.manage');
        $bank = $this->banks->save(null, $this->banks->validate($request->all()), $this->actor($request));
        Inertia::flash('message', "Bank account {$bank->code} added.");

        return to_route('accounting.settings.edit');
    }

    public function update(Request $request, BankAccount $bankAccount): RedirectResponse
    {
        Gate::authorize('accounting.settings.manage');
        abort_unless($bankAccount->company_id === Company::current()->id, 404);
        $bank = $this->banks->save($bankAccount, $this->banks->validate($request->all(), $bankAccount), $this->actor($request));
        Inertia::flash('message', "Bank account {$bank->code} saved.");

        return to_route('accounting.settings.edit');
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
