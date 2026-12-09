<?php

namespace Tests\Feature\Accounting;

use App\Accounting\BooksLock;
use App\Accounting\Enums\LedgerMode;
use App\Accounting\Enums\ManualJournalStatus;
use App\Inventory\Enums\JournalStatus;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournalLine;
use App\Models\ManualJournal;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class OpeningBalancesTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private User $preparer;

    private User $poster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
        $this->withoutVite();
        $this->preparer = User::factory()->withRole('accountant')->create();
        $this->poster = User::factory()->admin()->create();
        config(['inventory.gl_driver' => null]);
        AccountingSetting::current()->forceFill(['ledger_mode' => LedgerMode::BuiltIn])->save();
    }

    private function id(string $code): int
    {
        return (int) GlAccount::query()->where('company_id', Company::current()->id)->where('code', $code)->value('id');
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $lines  [code, debit, credit] */
    private function prepare(array $lines, ?string $goLive = null): TestResponse
    {
        return $this->actingAs($this->preparer)->post(route('accounting.opening-balances.store'), [
            'go_live' => $goLive ?? CarbonImmutable::today()->toDateString(),
            'memo' => 'Cut-over',
            'lines' => array_map(fn (array $line): array => ['gl_account_id' => $this->id($line[0]), 'debit' => $line[1], 'credit' => $line[2]], $lines),
        ]);
    }

    public function test_the_grid_lists_postable_accounts_and_greys_out_control_accounts(): void
    {
        $this->actingAs($this->preparer)->get(route('accounting.opening-balances.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounting/opening-balances/index')
                ->where('journal', null)
                ->where('equity.code', '3900')
                ->where('can', ['prepare' => true, 'post' => true])
                ->where('grid', fn ($grid): bool => collect($grid)->contains(fn (array $row): bool => $row['code'] === '1000' && $row['control'] === null)
                    && collect($grid)->contains(fn (array $row): bool => $row['code'] === '2100' && str_contains((string) $row['control'], 'Accounts payable'))
                    && collect($grid)->contains(fn (array $row): bool => $row['code'] === '1150' && str_contains((string) $row['control'], 'stock opening balance'))
                    && collect($grid)->contains(fn (array $row): bool => $row['code'] === '1100' && str_contains((string) $row['control'], 'Sales'))
                    && collect($grid)->contains(fn (array $row): bool => $row['code'] === '1510' && str_contains((string) $row['control'], 'Asset register'))
                    && ! collect($grid)->contains(fn (array $row): bool => in_array($row['code'], ['3900', '1010'], true))));
    }

    public function test_prepared_by_one_user_and_posted_by_another_with_the_difference_to_3900(): void
    {
        $goLive = CarbonImmutable::today()->subDays(3);
        $this->prepare([['1000', '5,000.00', ''], ['2300', '', '2000'], ['6010', '0', '']], $goLive->toDateString())->assertSessionHasNoErrors();

        $journal = ManualJournal::query()->firstOrFail();
        $this->assertSame('OBJ-'.$goLive->subDay()->year.'-0001', $journal->number);
        $this->assertSame($goLive->subDay()->toDateString(), $journal->entry_date->toDateString());
        $this->assertSame(ManualJournalStatus::Draft, $journal->status);
        $this->assertCount(2, $journal->lines);

        $this->actingAs($this->preparer)->get(route('accounting.opening-balances.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('journal.number', $journal->number)
                ->where('journal.is_preparer', true)
                ->where('journal.difference', ['amount' => '3,000.00', 'side' => 'Cr']));

        // The preparer cannot post, even holding accounting.journals.post.
        $this->actingAs($this->preparer)->post(route('accounting.opening-balances.post', $journal))
            ->assertSessionHasErrors(['journal' => 'You prepared this journal, so someone else must post it.']);
        $this->assertSame(0, AccountingJournalEntry::query()->count());

        $this->actingAs($this->poster)->post(route('accounting.opening-balances.post', $journal))->assertSessionHasNoErrors();

        $journal->refresh();
        $this->assertSame(ManualJournalStatus::Posted, $journal->status);
        $this->assertSame($this->poster->id, $journal->posted_by);
        $entries = AccountingJournalEntry::query()->orderBy('id')->get();
        $this->assertSame([['1000', '3900', '5000.0000'], ['3900', '2300', '2000.0000']], $entries->map(fn (AccountingJournalEntry $entry): array => [$entry->debit_account, $entry->credit_account, $entry->amount])->all());
        $this->assertTrue($entries->every(fn (AccountingJournalEntry $entry): bool => $entry->source_type === 'manual_journal' && $entry->entry_date->toDateString() === $goLive->subDay()->toDateString()));

        // Built-in ledger: posted straight to the GL; 3900 carries the difference as a credit.
        $this->assertTrue($entries->every(fn (AccountingJournalEntry $entry): bool => $entry->status === JournalStatus::Posted));
        $equity = GlJournalLine::query()->where('gl_account_id', $this->id('3900'))->get();
        $this->assertSame('3000.0000', number_format((float) $equity->sum('credit') - (float) $equity->sum('debit'), 4, '.', ''));

        $this->actingAs($this->poster)->post(route('accounting.opening-balances.post', $journal))->assertSessionHasErrors('journal');
        $this->actingAs($this->preparer)->put(route('accounting.opening-balances.update', $journal), ['go_live' => $goLive->toDateString(), 'lines' => []])->assertSessionHasErrors();
        $this->assertSame(2, AccountingJournalEntry::query()->count());
    }

    public function test_control_accounts_and_the_equity_account_are_refused(): void
    {
        $this->prepare([['1000', '100', ''], ['2100', '', '100']])->assertSessionHasErrors(['lines.1.gl_account_id']);
        $this->prepare([['1100', '100', '']])->assertSessionHasErrors(['lines.0.gl_account_id']);
        $this->prepare([['3900', '100', '']])->assertSessionHasErrors(['lines.0.gl_account_id']);
        $this->prepare([['1000', '100', '50']])->assertSessionHasErrors(['lines.0.debit']);
        $this->prepare([['1000', '-5', '']])->assertSessionHasErrors(['lines.0.debit']);
        $this->prepare([])->assertSessionHasErrors(['lines']);

        $this->assertSame(0, ManualJournal::query()->count());
    }

    public function test_the_lock_applies_to_the_as_of_date(): void
    {
        $goLive = CarbonImmutable::today()->subDays(2);
        $this->prepare([['1000', '100', '']], $goLive->toDateString())->assertSessionHasNoErrors();
        app(BooksLock::class)->closeUntil($goLive, $this->poster);

        $this->actingAs($this->poster)->post(route('accounting.opening-balances.post', ManualJournal::query()->firstOrFail()))
            ->assertSessionHasErrors(['journals' => "The books are closed up to {$goLive->format('d M Y')}. Post in an open period."]);
        $this->assertSame(ManualJournalStatus::Draft, ManualJournal::query()->firstOrFail()->status);
    }

    public function test_a_draft_can_be_changed_or_discarded_and_only_one_draft_exists(): void
    {
        $this->prepare([['1000', '100', '']])->assertSessionHasNoErrors();
        $journal = ManualJournal::query()->firstOrFail();
        $this->prepare([['1000', '200', '']])->assertSessionHasErrors('journal');

        $this->actingAs($this->preparer)->put(route('accounting.opening-balances.update', $journal), [
            'go_live' => CarbonImmutable::today()->toDateString(),
            'lines' => [['gl_account_id' => $this->id('1020'), 'debit' => '75', 'credit' => '']],
        ])->assertSessionHasNoErrors();
        $this->assertSame([$this->id('1020')], $journal->lines()->pluck('gl_account_id')->all());

        $this->actingAs($this->preparer)->delete(route('accounting.opening-balances.destroy', $journal))->assertSessionHasNoErrors();
        $this->assertSame(0, ManualJournal::query()->count());
    }

    public function test_preparing_and_posting_need_their_keys(): void
    {
        $poster = User::factory()->create(['role_id' => $this->roleWith(['accounting.journals.post'])->id]);
        $nobody = User::factory()->create(['role_id' => $this->roleWith(['accounting.ledger.view'])->id]);

        $this->actingAs($nobody)->get(route('accounting.opening-balances.index'))->assertForbidden();
        $this->actingAs($poster)->get(route('accounting.opening-balances.index'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('can', ['prepare' => false, 'post' => true]));
        $this->actingAs($poster)->post(route('accounting.opening-balances.store'), ['go_live' => CarbonImmutable::today()->toDateString(), 'lines' => []])->assertForbidden();

        $this->prepare([['1000', '100', '']])->assertSessionHasNoErrors();
        $preparerOnly = User::factory()->create(['role_id' => $this->roleWith(['accounting.journals.create'])->id]);
        $this->actingAs($preparerOnly)->post(route('accounting.opening-balances.post', ManualJournal::query()->firstOrFail()))->assertForbidden();
        $this->actingAs($poster)->post(route('accounting.opening-balances.post', ManualJournal::query()->firstOrFail()))->assertSessionHasNoErrors();
    }
}
