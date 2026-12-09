<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingJournal;
use App\Accounting\AccountingSources;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\LedgerMode;
use App\Inventory\Journal\JournalService;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class LedgerReportsTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
        $this->withoutVite();
        $this->accountant = User::factory()->withRole('accountant')->create();
        config(['inventory.gl_driver' => null]);
        AccountingSetting::current()->forceFill(['ledger_mode' => LedgerMode::BuiltIn])->save();
    }

    private function account(string $code): GlAccount
    {
        return GlAccount::query()->where('company_id', Company::current()->id)->where('code', $code)->firstOrFail();
    }

    /** Records and posts one entry. */
    private function posted(string $debit, string $credit, string $amount, CarbonImmutable $date, string $key): void
    {
        $entries = app(AccountingJournal::class)->record('test_source', crc32($key), $date, [['debit' => $debit, 'credit' => $credit, 'amount' => $amount, 'memo' => $key]], $key);
        app(JournalService::class)->postToGl($this->accountant, ['accounting' => $entries->modelKeys()], JournalService::emptyFilters());
    }

    public function test_the_general_ledger_has_an_opening_balance_and_a_running_balance(): void
    {
        $today = CarbonImmutable::today();
        $this->posted('1000', '3900', '1000', $today->subDays(20), 'a');   // before the period
        $this->posted('6300', '1000', '150.50', $today->subDays(5), 'b');
        $this->posted('1000', '4100', '40', $today->subDays(2), 'c');
        $this->posted('6300', '2300', '999', $today->subDays(1), 'd');     // another account

        $cash = $this->account('1000');
        $this->actingAs($this->accountant)
            ->get(route('accounting.ledger.index', ['account' => $cash->id, 'from' => $today->subDays(10)->toDateString(), 'to' => $today->toDateString()]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounting/ledger/index')
                ->where('account.code', '1000')
                ->where('ledger.opening', ['amount' => '1,000.00', 'side' => 'Dr'])
                ->has('ledger.lines', 2)
                ->where('ledger.lines.0.credit', '150.50')
                ->where('ledger.lines.0.balance', ['amount' => '849.50', 'side' => 'Dr'])
                ->where('ledger.lines.0.memo', 'b')
                ->where('ledger.lines.0.source.label', 'test_source #'.crc32('b'))
                ->where('ledger.lines.1.debit', '40.00')
                ->where('ledger.lines.1.balance', ['amount' => '889.50', 'side' => 'Dr'])
                ->where('ledger.debit', '40.00')
                ->where('ledger.credit', '150.50')
                ->where('ledger.closing', ['amount' => '889.50', 'side' => 'Dr']));

        // A credit-balance account shows Cr.
        $this->actingAs($this->accountant)
            ->get(route('accounting.ledger.index', ['account' => $this->account('3900')->id, 'from' => $today->subDays(30)->toDateString(), 'to' => $today->toDateString()]))
            ->assertInertia(fn (Assert $page) => $page->where('ledger.opening.side', '')->where('ledger.closing', ['amount' => '1,000.00', 'side' => 'Cr']));

        $this->actingAs($this->accountant)
            ->get(route('accounting.ledger.export-xlsx', ['account' => $cash->id, 'from' => $today->subDays(10)->toDateString(), 'to' => $today->toDateString()]))
            ->assertOk()
            ->assertDownload();
    }

    public function test_the_general_ledger_drills_down_to_a_registered_source(): void
    {
        AccountingJournal::registerSource('test_source', 'Test', fn (int $id): string => '/test/'.$id, fn (array $ids): array => array_fill_keys($ids, 'TS-1'));

        try {
            $this->posted('1000', '3900', '10', CarbonImmutable::today(), 'z');
            $this->actingAs($this->accountant)
                ->get(route('accounting.ledger.index', ['account' => $this->account('1000')->id]))
                ->assertInertia(fn (Assert $page) => $page->where('ledger.lines.0.source', ['label' => 'TS-1', 'href' => '/test/'.crc32('z')]));
        } finally {
            AccountingSources::forget('test_source');
        }
    }

    public function test_the_trial_balance_balances_with_header_subtotals_and_counts_pending_entries(): void
    {
        $today = CarbonImmutable::today();
        $bank = GlAccount::query()->create([
            'company_id' => Company::current()->id, 'code' => '1011', 'name' => 'BDO current', 'type' => AccountType::Asset,
            'normal_balance' => AccountType::Asset->normalBalance(), 'parent_id' => $this->account('1010')->id,
            'is_header' => false, 'is_control' => false, 'status' => AccountStatus::Active,
        ]);
        $this->posted('1011', '3900', '5000', $today->subDays(3), 'tb-1');
        $this->posted('6300', '1011', '25', $today->subDays(2), 'tb-2');
        $this->posted('6010', '2300', '700', $today->subDays(1), 'tb-3');
        $this->posted('6010', '2300', '1', $today->addDay(), 'tb-future');
        // Pending (not posted) entry dated today counts in the banner only.
        app(AccountingJournal::class)->record('test_source', 77, $today, [['debit' => '6300', 'credit' => '1000', 'amount' => '9']], 'pending-1');

        $this->actingAs($this->accountant)
            ->get(route('accounting.trial-balance.index', ['as_of' => $today->toDateString()]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounting/trial-balance/index')
                ->where('pending', 1)
                ->where('totals.debit', '5,700.00')
                ->where('totals.credit', '5,700.00')
                ->where('totals.difference', '0.00')
                ->where('totals.balanced', true)
                ->where('rows', fn ($rows): bool => collect($rows)->contains(fn (array $row): bool => $row['code'] === '1010' && $row['is_header'] && $row['debit'] === '4,975.00')
                    && collect($rows)->contains(fn (array $row): bool => $row['code'] === '1011' && ! $row['is_header'] && $row['depth'] === 1 && $row['debit'] === '4,975.00')
                    && collect($rows)->contains(fn (array $row): bool => $row['code'] === '6000' && $row['is_header'] && $row['debit'] === '725.00')
                    && collect($rows)->contains(fn (array $row): bool => $row['code'] === '3900' && $row['credit'] === '5,000.00')
                    && collect($rows)->contains(fn (array $row): bool => $row['code'] === '2300' && $row['credit'] === '700.00')));

        $this->assertSame('1011', $bank->code);
        $this->actingAs($this->accountant)->get(route('accounting.trial-balance.export-xlsx', ['as_of' => $today->toDateString()]))->assertOk()->assertDownload();
    }

    public function test_the_ledger_screens_need_the_ledger_key(): void
    {
        $other = User::factory()->create(['role_id' => $this->roleWith(['inventory.reports.view'])->id]);

        $this->actingAs($other)->get(route('accounting.ledger.index'))->assertForbidden();
        $this->actingAs($other)->get(route('accounting.trial-balance.index'))->assertForbidden();
        $this->actingAs($other)->get(route('accounting.trial-balance.export-xlsx'))->assertForbidden();

        $viewer = User::factory()->create(['role_id' => $this->roleWith(['accounting.ledger.view'])->id]);
        $this->actingAs($viewer)->get(route('accounting.ledger.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('ledger', null));
        $this->actingAs($viewer)->get(route('accounting.trial-balance.index'))->assertOk();
    }
}
