<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\BooksLock;
use App\Accounting\Enums\ManualJournalKind;
use App\Accounting\Enums\ManualJournalStatus;
use App\Accounting\OpeningBalances;
use App\Http\Controllers\Controller;
use App\Inventory\Format;
use App\Models\Company;
use App\Models\ManualJournal;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounting › GL opening balances: prepare the OBJ- journal (accounting.journals.create), post it as another user
 * (accounting.journals.post). The page shows the draft being prepared, or a posted journal read-only.
 */
class OpeningBalanceController extends Controller
{
    public function __construct(private readonly OpeningBalances $openings) {}

    public function index(Request $request): Response
    {
        abort_unless(Gate::any(['accounting.journals.create', 'accounting.journals.post']), 403);
        $companyId = Company::current()->id;
        $journals = ManualJournal::query()->with(['creator:id,name', 'poster:id,name'])
            ->where('company_id', $companyId)->where('kind', ManualJournalKind::Opening)->latest('id')->get();
        $requested = filter_var($request->input('journal'), FILTER_VALIDATE_INT);
        $current = $requested !== false ? $journals->firstWhere('id', $requested) : ($journals->firstWhere('status', ManualJournalStatus::Draft) ?? $journals->first());
        $current?->load('lines.account');
        $equity = $this->openings->equityAccount();
        $user = $request->user();
        $values = [];

        foreach ($current === null ? [] : $current->lines as $line) {
            $values[$line->gl_account_id] = [
                'debit' => BigDecimal::of($line->debit)->isZero() ? '' : (string) BigDecimal::of($line->debit)->toScale(2),
                'credit' => BigDecimal::of($line->credit)->isZero() ? '' : (string) BigDecimal::of($line->credit)->toScale(2),
            ];
        }

        $firstOpen = app(BooksLock::class)->firstOpenDate();

        return Inertia::render('accounting/opening-balances/index', [
            'journal' => $current === null ? null : [
                'id' => $current->id,
                'number' => $current->number,
                'status' => $current->status->value,
                'status_label' => $current->status->label(),
                'as_of' => $current->entry_date->toDateString(),
                'go_live' => $current->entry_date->addDay()->toDateString(),
                'memo' => $current->memo,
                'prepared_by' => $current->creator?->name,
                'posted_by' => $current->poster?->name,
                'posted_at' => $current->posted_at?->format('j M Y'),
                'is_preparer' => $user instanceof User && ($current->created_by === $user->id || $current->updated_by === $user->id),
                ...$this->totals($current),
            ],
            'journals' => $journals->map(fn (ManualJournal $journal): array => [
                'id' => $journal->id,
                'number' => $journal->number,
                'status_label' => $journal->status->label(),
                'as_of' => $journal->entry_date->toDateString(),
            ])->values()->all(),
            'values' => (object) $values,
            'grid' => array_map(fn (array $row): array => [
                'id' => $row['account']->id,
                'code' => $row['account']->code,
                'name' => $row['account']->name,
                'type' => $row['account']->type->label(),
                'normal' => $row['account']->normal_balance->value === 'debit' ? 'Dr' : 'Cr',
                'control' => $row['control'],
            ], $this->openings->grid()),
            'equity' => ['code' => $equity->code, 'name' => $equity->name],
            'defaultGoLive' => ($firstOpen ?? CarbonImmutable::today())->toDateString(),
            'can' => [
                'prepare' => Gate::allows('accounting.journals.create'),
                'post' => Gate::allows('accounting.journals.post'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.journals.create');
        [$goLive, $lines, $memo] = $this->input($request);
        $journal = $this->openings->save(null, $goLive, $lines, $memo, $this->actor($request));
        Inertia::flash('message', "Saved {$journal->number}. Another user with posting rights posts it.");

        return to_route('accounting.opening-balances.index', ['journal' => $journal->id]);
    }

    public function update(Request $request, ManualJournal $journal): RedirectResponse
    {
        Gate::authorize('accounting.journals.create');
        $this->own($journal);
        [$goLive, $lines, $memo] = $this->input($request);
        $journal = $this->openings->save($journal, $goLive, $lines, $memo, $this->actor($request));
        Inertia::flash('message', "Saved {$journal->number}.");

        return to_route('accounting.opening-balances.index', ['journal' => $journal->id]);
    }

    public function destroy(ManualJournal $journal): RedirectResponse
    {
        Gate::authorize('accounting.journals.create');
        $this->own($journal);
        $this->openings->discard($journal);
        Inertia::flash('message', "Discarded the draft {$journal->number}.");

        return to_route('accounting.opening-balances.index');
    }

    public function post(Request $request, ManualJournal $journal): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $this->own($journal);
        $journal = $this->openings->post($journal, $this->actor($request));
        Inertia::flash('message', "Posted {$journal->number}.");

        return to_route('accounting.opening-balances.index', ['journal' => $journal->id]);
    }

    /** @return array{debit: string, credit: string, difference: array{amount: string, side: 'Dr'|'Cr'|''}} */
    private function totals(ManualJournal $journal): array
    {
        $totals = $this->openings->totals($journal);

        return ['debit' => Format::money($totals['debit']), 'credit' => Format::money($totals['credit']), 'difference' => self::equity($totals['difference'])];
    }

    /** @return array{amount: string, side: 'Dr'|'Cr'|''} the equity line: a debit surplus is credited to equity */
    public static function equity(BigDecimal $difference): array
    {
        return [
            'amount' => Format::money($difference->abs()),
            'side' => $difference->isPositive() ? 'Cr' : ($difference->isNegative() ? 'Dr' : ''),
        ];
    }

    /** @return array{0: CarbonImmutable, 1: list<array{gl_account_id: int, debit: string, credit: string}>, 2: string|null} */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'go_live' => ['required', 'date_format:Y-m-d'],
            'memo' => ['nullable', 'string', 'max:250'],
            'lines' => ['present', 'array', 'max:2000'],
            'lines.*.gl_account_id' => ['required', 'integer'],
            'lines.*.debit' => ['nullable', 'string', 'max:20'],
            'lines.*.credit' => ['nullable', 'string', 'max:20'],
        ], [
            'go_live.*' => 'Enter the go-live date as YYYY-MM-DD.',
        ]);
        $lines = [];

        foreach ((array) $data['lines'] as $line) {
            $lines[] = [
                'gl_account_id' => (int) $line['gl_account_id'],
                'debit' => (string) ($line['debit'] ?? ''),
                'credit' => (string) ($line['credit'] ?? ''),
            ];
        }

        return [CarbonImmutable::parse((string) $data['go_live'])->startOfDay(), $lines, isset($data['memo']) ? (string) $data['memo'] : null];
    }

    private function own(ManualJournal $journal): void
    {
        abort_unless($journal->company_id === Company::current()->id && $journal->kind === ManualJournalKind::Opening, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
