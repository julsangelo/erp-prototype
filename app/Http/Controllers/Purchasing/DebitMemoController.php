<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\User;
use App\Purchasing\DebitMemoService;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Purchasing\SupplierInvoicePresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class DebitMemoController extends Controller
{
    private const int PAGE_SIZE = 20;

    public function __construct(
        private readonly DebitMemoService $memos,
        private readonly SupplierInvoicePresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('purchasing.orders.view');

        $status = $request->query('status');
        $status = is_string($status) && DebitMemoStatus::tryFrom($status) !== null ? $status : 'all';
        $prices = $this->presenter->showPrices();
        $base = DebitMemo::query()->where('company_id', Company::current()->id);
        $counts = (clone $base)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $tabs = [['value' => 'all', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (DebitMemoStatus::cases() as $case) {
            $tabs[] = ['value' => $case->value, 'label' => $case->label(), 'count' => (int) ($counts[$case->value] ?? 0)];
        }

        $memos = (clone $base)
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->with(['supplier:id,name,tin', 'invoice:id,number,supplier_invoice_no'])
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE)
            ->withQueryString();

        return Inertia::render('purchasing/debit-memos/index', [
            'status' => $status,
            'statusTabs' => $tabs,
            'canViewPrices' => $prices,
            'memos' => $memos->through(fn (DebitMemo $memo): array => $this->presenter->debitMemo($memo, $prices)),
        ]);
    }

    public function show(Request $request, DebitMemo $debitMemo): Response
    {
        Gate::authorize('purchasing.orders.view');
        $this->ensureCompany($debitMemo);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return Inertia::render('purchasing/debit-memos/show', [
            'memo' => $this->presenter->debitMemo($debitMemo, $this->presenter->showPrices()),
            'can' => ['post' => $user->can('accounting.journals.post') && $debitMemo->status === DebitMemoStatus::Draft && $debitMemo->created_by !== $user->id],
        ]);
    }

    public function post(Request $request, DebitMemo $debitMemo): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $this->ensureCompany($debitMemo);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $this->memos->post($debitMemo, $user);

        Inertia::flash('message', "Debit memo {$debitMemo->number} posted.");

        return to_route('purchasing.debit-memos.show', $debitMemo);
    }

    private function ensureCompany(DebitMemo $memo): void
    {
        abort_unless($memo->company_id === Company::current()->id, 404);
    }
}
