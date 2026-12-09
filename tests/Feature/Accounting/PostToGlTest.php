<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingJournal;
use App\Accounting\BooksLock;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\LedgerMode;
use App\Inventory\Enums\JournalStatus;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournal;
use App\Models\GlJournalLine;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\JournalExportBatch;
use App\Models\ManualJournal;
use App\Models\PurchaseJournalEntry;
use App\Models\SupplierInvoice;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class PostToGlTest extends TestCase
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
        $this->ledger(LedgerMode::BuiltIn);
    }

    private function ledger(LedgerMode $mode): void
    {
        AccountingSetting::current()->forceFill(['ledger_mode' => $mode])->save();
    }

    private function purchaseEntry(string $debit = '1410', string $credit = '2100', ?string $date = null): int
    {
        return DB::table('purchase_journal_entries')->insertGetId([
            'company_id' => Company::current()->id,
            'source_type' => (new SupplierInvoice)->getMorphClass(),
            'source_id' => 999,
            'entry_date' => $date ?? now()->toDateString(),
            'debit_account' => $debit,
            'credit_account' => $credit,
            'amount' => '120.0000',
            'memo' => 'Input VAT',
            'status' => JournalStatus::Pending->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function accountingEntry(string $amount = '300', ?CarbonImmutable $date = null, string $key = 'pv-1', int $source = 5): AccountingJournalEntry
    {
        return app(AccountingJournal::class)->record('payment_voucher', $source, $date ?? CarbonImmutable::today(), [
            ['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => $amount, 'memo' => 'Paid supplier'],
        ], $key)->firstOrFail();
    }

    private function postGl(array $data = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->accountant)->post(route('accounting.journals.post-to-gl'), $data);
    }

    public function test_post_to_gl_writes_one_balanced_journal_per_document_from_all_three_tables(): void
    {
        $this->receive(Item::factory()->create(), '2', '10');
        $this->purchaseEntry();
        $this->accountingEntry();

        $this->postGl()->assertSessionHasNoErrors();

        $journals = GlJournal::query()->orderBy('id')->get();
        $this->assertCount(3, $journals);
        $year = now()->year;
        $this->assertSame(["GL-{$year}-0001", "GL-{$year}-0002", "GL-{$year}-0003"], $journals->pluck('number')->all());
        $this->assertSame(now()->format('Y-m'), $journals[0]->period);

        foreach ($journals as $journal) {
            $lines = GlJournalLine::query()->where('gl_journal_id', $journal->id)->get();
            $this->assertCount($journal->entry_count * 2, $lines);
            $debit = $lines->reduce(fn (BigDecimal $sum, GlJournalLine $line): BigDecimal => $sum->plus($line->debit), BigDecimal::zero());
            $credit = $lines->reduce(fn (BigDecimal $sum, GlJournalLine $line): BigDecimal => $sum->plus($line->credit), BigDecimal::zero());
            $this->assertTrue($debit->isEqualTo($credit), "Journal {$journal->number} must balance.");
            $this->assertTrue($debit->isEqualTo($journal->total));
        }

        $this->assertEqualsCanonicalizing(['inventory', 'purchasing', 'accounting'], GlJournalLine::query()->distinct()->pluck('source_entry_type')->all());
        $this->assertSame(0, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());
        $this->assertSame(JournalStatus::Posted, PurchaseJournalEntry::query()->firstOrFail()->status);
        $accounting = AccountingJournalEntry::query()->firstOrFail();
        $this->assertSame(JournalStatus::Posted, $accounting->status);
        $this->assertNotNull($accounting->gl_journal_id);

        $line = GlJournalLine::query()->where('source_entry_type', 'accounting')->where('debit', '>', 0)->firstOrFail();
        $this->assertSame(GlAccount::query()->where('company_id', Company::current()->id)->where('code', '2100')->value('id'), $line->gl_account_id);
        $this->assertSame('300.0000', $line->debit);
        $this->assertSame('Paid supplier', $line->memo);
    }

    public function test_selected_entries_of_each_table_are_posted_alone(): void
    {
        $purchase = $this->purchaseEntry();
        $entry = $this->accountingEntry();
        $this->receive(Item::factory()->create(), '1', '5');

        $this->postGl(['purchasing_ids' => [$purchase], 'accounting_ids' => [$entry->id]])->assertSessionHasNoErrors();

        $this->assertSame(2, GlJournal::query()->count());
        $this->assertSame(1, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());
    }

    public function test_an_account_not_ready_blocks_the_post(): void
    {
        $this->accountingEntry();
        GlAccount::query()->where('company_id', Company::current()->id)->where('code', '1000')->update(['status' => AccountStatus::NeedsReview]);

        $this->postGl()->assertSessionHasErrors(['journals' => 'Account 1000 is not ready for posting (archived, header or needs review). Fix it in the chart of accounts first.']);
        $this->assertSame(0, GlJournal::query()->count());
        $this->assertSame(0, GlJournalLine::query()->count());
    }

    public function test_closed_books_block_the_post(): void
    {
        $date = CarbonImmutable::today()->subDays(4);
        $this->accountingEntry('50', $date);
        app(BooksLock::class)->closeUntil($date, $this->accountant);

        $this->postGl()->assertSessionHasErrors(['journals' => "The books are closed up to {$date->format('d M Y')}. Post in an open period."]);
        $this->assertSame(JournalStatus::Pending, AccountingJournalEntry::query()->firstOrFail()->status);
    }

    public function test_posting_twice_never_posts_an_entry_twice(): void
    {
        $entry = $this->accountingEntry();

        $this->postGl(['accounting_ids' => [$entry->id]])->assertSessionHasNoErrors();
        $this->postGl(['accounting_ids' => [$entry->id]])->assertSessionHasErrors(['journals' => 'Some selected entries are already posted or exported. Refresh the list and try again.']);
        $this->postGl()->assertSessionHasErrors(['journals' => 'There are no pending entries to hand over.']);

        $this->assertSame(1, GlJournal::query()->count());
        $this->assertSame(2, GlJournalLine::query()->count());
    }

    public function test_export_and_post_stay_exclusive_per_entry(): void
    {
        $exported = $this->accountingEntry('10', null, 'pv-a', 1);
        $posted = $this->accountingEntry('20', null, 'pv-b', 2);
        $purchase = $this->purchaseEntry();

        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'), ['accounting_ids' => [$exported->id], 'purchasing_ids' => [$purchase]])->assertSessionHasNoErrors();
        $this->postGl(['accounting_ids' => [$exported->id]])->assertSessionHasErrors('journals');
        $this->postGl(['purchasing_ids' => [$purchase]])->assertSessionHasErrors('journals');

        $this->postGl(['accounting_ids' => [$posted->id]])->assertSessionHasNoErrors();
        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'), ['accounting_ids' => [$posted->id]])->assertSessionHasErrors('journals');

        $this->assertSame(JournalStatus::Exported, $exported->refresh()->status);
        $this->assertNull($exported->gl_journal_id);
        $this->assertSame(JournalStatus::Exported, PurchaseJournalEntry::query()->findOrFail($purchase)->status);
        $this->assertSame(JournalStatus::Posted, $posted->refresh()->status);
        $this->assertNull($posted->export_batch_id);
    }

    public function test_a_concurrent_hand_over_never_takes_the_same_entry(): void
    {
        $first = $this->accountingEntry('10', null, 'pv-a', 1);
        $second = $this->accountingEntry('20', null, 'pv-b', 2);

        // Another request exports the first entry after this user loaded the list: the filter-wide post re-reads
        // the pending rows under lock and leaves it alone.
        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'), ['accounting_ids' => [$first->id]])->assertSessionHasNoErrors();
        $this->postGl()->assertSessionHasNoErrors();

        $this->assertSame(JournalStatus::Exported, $first->refresh()->status);
        $this->assertSame(0, GlJournalLine::query()->where('source_entry_type', 'accounting')->where('source_entry_id', $first->id)->count());
        $this->assertSame(JournalStatus::Posted, $second->refresh()->status);
        $this->assertSame(2, GlJournalLine::query()->count());
    }

    public function test_the_csv_carries_entries_of_every_table(): void
    {
        $this->receive(Item::factory()->create(), '1', '5');
        $this->purchaseEntry();
        $this->accountingEntry();
        $this->ledger(LedgerMode::ExternalCsv);

        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'))->assertSessionHasNoErrors();
        $batch = JournalExportBatch::query()->firstOrFail();
        $this->assertSame(3, $batch->entry_count);
        $csv = $this->actingAs($this->accountant)->get(route('accounting.journals.batches.download', $batch))->streamedContent();
        $this->assertStringContainsString('payment_voucher #5', $csv);
        $this->assertSame(4, count(array_filter(explode("\n", trim($csv)))));
    }

    public function test_purchase_entries_need_the_purchase_price_key_to_be_handed_over(): void
    {
        $purchase = $this->purchaseEntry();
        $this->receive(Item::factory()->create(), '1', '5');
        $poster = User::factory()->create(['role_id' => $this->roleWith(['accounting.journals.post', 'inventory.costs.view', 'inventory.reports.view'])->id]);

        $this->postGl(['purchasing_ids' => [$purchase]], $poster)->assertSessionHasErrors('journals');
        $this->postGl([], $poster)->assertSessionHasNoErrors();

        $this->assertSame(JournalStatus::Pending, PurchaseJournalEntry::query()->findOrFail($purchase)->status);
        $this->assertSame(0, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());
    }

    public function test_the_journal_list_shows_accounting_entries_with_their_source(): void
    {
        $journal = ManualJournal::query()->create([
            'company_id' => Company::current()->id, 'kind' => 'opening', 'number' => 'OBJ-2026-0007', 'entry_date' => now()->toDateString(), 'status' => 'posted',
        ]);
        app(AccountingJournal::class)->record('manual_journal', $journal->id, CarbonImmutable::today(), [['debit' => '1000', 'credit' => '3900', 'amount' => '5']], 'obj-7');

        $this->actingAs($this->accountant)->get(route('accounting.journals.index', ['source' => 'manual']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 1)
                ->where('entries.data.0.kind', 'accounting')
                ->where('entries.data.0.kind_label', 'Manual')
                ->where('entries.data.0.selectable', true)
                ->where('entries.data.0.source.label', 'OBJ-2026-0007')
                ->where('handOverPending', 1));
    }

    public function test_the_ledger_mode_switch_turns_post_to_gl_on_and_off(): void
    {
        $admin = User::factory()->admin()->create();
        $this->accountingEntry();
        $settings = ['ledger_mode' => 'external_csv', 'fiscal_year_start_month' => 1, 'per_warehouse_accounts' => false];

        $this->actingAs($admin)->put(route('accounting.settings.update'), $settings)->assertSessionHasNoErrors();
        $this->postGl()->assertSessionHasErrors('journals');

        $this->actingAs($admin)->put(route('accounting.settings.update'), [...$settings, 'ledger_mode' => 'built_in'])->assertSessionHasNoErrors();
        $this->postGl()->assertSessionHasNoErrors();
        $this->assertSame(1, GlJournal::query()->count());
    }
}
