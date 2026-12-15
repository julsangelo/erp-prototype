<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Valuation\ReceiptRevaluationService;
use App\Models\ActivityLog;
use App\Models\GlJournal;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\JournalExportBatch;
use App\Models\StockDocument;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

class JournalEntriesTest extends TestCase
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
    }

    /** A receipt with two lines (2 entries) and a delivery (1 entry). */
    private function seedEntries(): StockDocument
    {
        $a = Item::factory()->create();
        $b = Item::factory()->create();
        $receipt = $this->postDocument($this->draft(DocumentType::Receipt, [
            ['item_id' => $a->id, 'qty' => '10', 'uom_id' => $a->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '5'],
            ['item_id' => $b->id, 'qty' => '4', 'uom_id' => $b->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '2.5'],
        ]));
        $this->deliver($a, '2');

        return $receipt;
    }

    public function test_the_list_shows_entries_with_status_counts_and_totals(): void
    {
        $receipt = $this->seedEntries();

        $this->actingAs($this->accountant)->get(route('accounting.journals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounting/journals/index')
                ->where('statusCounts', ['all' => 3, 'pending' => 3, 'posted' => 0, 'exported' => 0])
                ->has('entries.data', 3)
                ->where('entries.data.2.source.label', $receipt->number)
                ->where('entries.data.2.debit', ['code' => '1150', 'name' => 'Inventory – Raw materials'])
                ->where('entries.data.2.amount', '50.00')
                ->where('totals.0', ['code' => '1150', 'name' => 'Inventory – Raw materials', 'debit' => '60.00', 'credit' => '10.00'])
                ->where('gl.enabled', false)
                ->where('can', ['post' => true, 'export' => true]));
    }

    public function test_amounts_are_hidden_without_cost_visibility_and_either_key_opens_the_list(): void
    {
        $this->seedEntries();

        $this->actingAs($this->userWith(['inventory.reports.view']))->get(route('accounting.journals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('entries.data.0.amount', null)
                ->where('totals', null)
                ->where('can', ['post' => false, 'export' => false]));

        $this->actingAs($this->userWith(['accounting.journals.post']))->get(route('accounting.journals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can', ['post' => true, 'export' => false])->where('batches', []));

        $this->actingAs($this->userWith(['inventory.items.view', 'inventory.costs.view']))->get(route('accounting.journals.index'))->assertForbidden();
    }

    public function test_export_locks_pending_entries_in_a_batch_that_can_be_downloaded_again(): void
    {
        $this->seedEntries();

        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $batch = JournalExportBatch::query()->sole();
        $this->assertSame(3, $batch->entry_count);
        $this->assertSame('70.0000', $batch->total);
        $this->assertSame(3, InventoryJournalEntry::query()->where('status', JournalStatus::Exported)->where('export_batch_id', $batch->id)->whereNotNull('exported_at')->count());
        $this->assertTrue(ActivityLog::query()->where('event', 'accounting.journals.exported')->exists());

        $csv = $this->actingAs($this->accountant)->get(route('accounting.journals.batches.download', $batch))->assertOk()->assertDownload()->streamedContent();
        $this->assertStringContainsString('Batch,Entry,Date,Source', $csv);
        $this->assertSame(4, count(array_filter(explode("\n", trim($csv)))));
        $this->assertStringContainsString('"Inventory – Raw materials"', $csv);

        // Nothing pending is left: a second export is refused and the batch stays as it was.
        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'))->assertSessionHasErrors('journals');
        $this->assertSame(1, JournalExportBatch::query()->count());
    }

    public function test_export_of_selected_entries_only_and_exported_entries_are_final(): void
    {
        $this->seedEntries();
        $ids = InventoryJournalEntry::query()->orderBy('id')->limit(2)->pluck('id')->all();

        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'), ['ids' => $ids])->assertSessionHasNoErrors();

        $this->assertSame(1, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());
        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'), ['ids' => $ids])->assertSessionHasErrors('journals');

        $entry = InventoryJournalEntry::query()->findOrFail($ids[0]);
        $entry->status = JournalStatus::Pending;

        $this->expectException(LogicException::class);
        $entry->save();
    }

    public function test_export_needs_cost_visibility(): void
    {
        $this->seedEntries();

        $this->actingAs($this->userWith(['accounting.journals.post']))->post(route('accounting.journals.export-csv'))->assertForbidden();
        $this->assertSame(0, JournalExportBatch::query()->count());
    }

    public function test_post_to_gl_is_refused_without_a_gl_module(): void
    {
        $this->seedEntries();
        config(['inventory.gl_driver' => null]);

        $this->actingAs($this->accountant)->post(route('accounting.journals.post-to-gl'))->assertSessionHasErrors('journals');
        $this->assertSame(0, GlJournal::query()->count());
        $this->assertSame(3, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());
    }

    public function test_post_to_gl_groups_pending_entries_per_source_document_into_balanced_journals(): void
    {
        $receipt = $this->seedEntries();
        config(['inventory.gl_driver' => 'database']);

        $this->actingAs($this->accountant)->get(route('accounting.journals.index'))
            ->assertInertia(fn (Assert $page) => $page->where('gl.enabled', true));
        $this->actingAs($this->accountant)->post(route('accounting.journals.post-to-gl'))->assertSessionHasNoErrors();

        $journals = GlJournal::query()->orderBy('id')->get();
        $this->assertCount(2, $journals);
        $this->assertSame([StockDocument::class, $receipt->id, $receipt->number, 2, '60.0000'], [
            $journals[0]->source_type, $journals[0]->source_id, $journals[0]->source_label, $journals[0]->entry_count, $journals[0]->total,
        ]);
        $this->assertSame(0, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());
        $this->assertSame(2, InventoryJournalEntry::query()->where('gl_journal_id', $journals[0]->id)->where('status', JournalStatus::Posted)->count());

        // Each journal balances: the debits of its entries equal their credits.
        foreach ($journals as $journal) {
            $entries = InventoryJournalEntry::query()->where('gl_journal_id', $journal->id)->get();
            $this->assertEqualsWithDelta((float) $journal->total, $entries->sum(fn (InventoryJournalEntry $entry): float => (float) $entry->amount), 0.00001);
        }

        // Posted entries cannot be exported afterwards.
        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'))->assertSessionHasErrors('journals');
    }

    public function test_revaluation_entries_are_listed_with_their_source(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '5');
        app(ReceiptRevaluationService::class)->post(
            [['stock_document_line_id' => (int) $receipt->lines()->value('id'), 'amount' => '20']],
            '2120', 'landed_cost', 7, CarbonImmutable::today(), $this->manager, 'je-lc-1',
        );
        config(['inventory.gl_driver' => 'database']);

        $this->actingAs($this->accountant)->get(route('accounting.journals.index', ['search' => '2120']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 1)
                ->where('entries.data.0.source', ['label' => 'landed_cost #7', 'href' => null])
                ->where('entries.data.0.credit.name', 'Accrued freight / import costs'));

        $this->actingAs($this->accountant)->post(route('accounting.journals.post-to-gl'))->assertSessionHasNoErrors();
        $this->assertTrue(GlJournal::query()->where('source_type', 'landed_cost')->where('source_id', 7)->exists());
    }
}
