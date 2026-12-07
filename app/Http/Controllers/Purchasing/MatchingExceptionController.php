<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\SupplierInvoicePresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Supplier invoices that did not match (or were put on hold) and need a person's decision.
 */
class MatchingExceptionController extends Controller
{
    public function __construct(private readonly SupplierInvoicePresenter $presenter) {}

    public function index(Request $request): Response
    {
        Gate::authorize('purchasing.orders.view');

        $type = $request->query('type');
        $type = is_string($type) && MatchStatus::tryFrom($type) !== null && $type !== MatchStatus::Ok->value ? $type : 'all';
        $prices = $this->presenter->showPrices();

        $base = SupplierInvoice::query()
            ->where('company_id', Company::current()->id)
            ->whereIn('status', [SupplierInvoiceStatus::Exception, SupplierInvoiceStatus::OnHold]);
        $total = (clone $base)->count();
        $invoices = (clone $base)
            ->when($type !== 'all', fn ($query) => $query->where('exception_type', $type))
            ->with('supplier:id,name')
            ->orderBy('invoice_date')
            ->orderBy('id')
            ->limit(200)
            ->get();

        $selectedId = filter_var($request->query('invoice'), FILTER_VALIDATE_INT);
        $selected = $invoices->firstWhere('id', $selectedId) ?? $invoices->first();
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return Inertia::render('purchasing/exceptions/index', [
            'type' => $type,
            'types' => [
                ['value' => 'all', 'label' => 'All exceptions'],
                ['value' => MatchStatus::Price->value, 'label' => 'Price'],
                ['value' => MatchStatus::Qty->value, 'label' => 'Quantity'],
                ['value' => MatchStatus::NoReceipt->value, 'label' => 'No receipt or acceptance'],
            ],
            'total' => $total,
            'canViewPrices' => $prices,
            'rows' => $invoices->map(fn (SupplierInvoice $invoice): array => $this->presenter->exceptionRow($invoice, $prices))->values()->all(),
            'selected' => $selected === null ? null : $this->presenter->exceptionDetail($selected, $user),
        ]);
    }
}
