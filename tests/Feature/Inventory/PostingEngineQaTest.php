<?php

namespace Tests\Feature\Inventory;

use App\Inventory\AccountResolver;
use App\Inventory\DocumentService;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\PostingService;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemUomConversion;
use App\Models\OpeningBalanceImport;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\Uom;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

/**
 * QA / UAT attacks on the posting engine: money math, reversals, immutability, SoD, freeze, idempotency,
 * UoM rounding, the GL matrix and cost visibility.
 */
class PostingEngineQaTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installLegacyAccountColumns();
        $this->withoutVite();
        $this->setUpInventory();
    }

    // ---- Money math -------------------------------------------------------------------------------

    public function test_the_last_units_take_the_remaining_value_so_nothing_is_left_unbooked(): void
    {
        $item = Item::factory()->create();
        $case = $this->unitOf($item, 'case3', '3');
        $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $case->id, 'to_location_id' => $this->stock->id, 'unit_cost' => '10',
        ]]));
        $this->assertSame('3.333333', $this->valuation($item)->average_cost);

        $this->deliver($item, '1');
        $this->deliver($item, '1');
        $last = $this->deliver($item, '1');

        $this->assertSame('3.3334', StockMove::query()->where('document_id', $last->id)->sole()->total_cost);
        $this->assertSame('0.0000', $this->valuation($item)->total_value);
        $this->assertSame('10.0000', (string) $this->sumJournal($item, debit: '5100'));
        $this->assertLedgerReconciles($item);
    }

    public function test_a_transfer_that_empties_a_location_carries_its_whole_value(): void
    {
        $item = Item::factory()->create();
        $case = $this->unitOf($item, 'pallet', '3000');
        $bin = $this->secondLocation();
        $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $case->id, 'to_location_id' => $this->stock->id, 'unit_cost' => '10000',
        ]]));

        $this->postDocument($this->draft(DocumentType::Transfer, [['item_id' => $item->id, 'qty' => '3000', 'uom_id' => $item->base_uom_id]], [
            'from_location_id' => $this->stock->id, 'to_location_id' => $bin->id,
        ]));

        $this->assertSame('10000.0000', StockBalance::query()->where('item_id', $item->id)->where('location_id', $bin->id)->value('value'));
        // 3000 × 3.333333 would only carry 9,999.999.
        $this->assertLedgerReconciles($item);
    }

    public function test_journal_rows_are_balanced_and_each_links_to_its_move_and_document(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '12.5');
        $this->deliver($item, '3');
        $bin = $this->secondLocation();
        $this->postDocument($this->draft(DocumentType::Transfer, [['item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id]], [
            'from_location_id' => $this->stock->id, 'to_location_id' => $bin->id,
        ]));

        foreach (InventoryJournalEntry::query()->get() as $entry) {
            $this->assertNotSame($entry->debit_account, $entry->credit_account);
            $this->assertTrue(BigDecimal::of($entry->amount)->isPositive());
            $move = StockMove::query()->findOrFail($entry->stock_move_id);
            $this->assertSame($entry->stock_document_id, $move->document_id);
            $this->assertSame($move->total_cost, $entry->amount);
        }

        $this->assertSame(2, InventoryJournalEntry::query()->count(), 'Transfers must not write journal rows.');
        $this->assertLedgerReconciles($item);
    }

    public function test_the_gl_matrix_per_document_type(): void
    {
        $this->features(on: [Feature::AdjustmentApproval]);
        $finished = ItemCategory::factory()->create(['inventory_account' => '1140']);
        $raw = Item::factory()->create();
        $good = Item::factory()->create(['category_id' => $finished->id]);
        $approver = User::factory()->withRole('inventory_manager')->create();

        $receipt = $this->receive($raw, '10', '10');
        $fgReceipt = $this->receive($good, '10', '20');
        $delivery = $this->deliver($good, '2');
        $gain = $this->approved($this->draft(DocumentType::Adjustment, [
            ['item_id' => $raw->id, 'qty' => '1', 'uom_id' => $raw->base_uom_id, 'direction' => 'gain', 'to_location_id' => $this->stock->id, 'unit_cost' => '10'],
        ]), $approver);
        $loss = $this->approved($this->draft(DocumentType::Adjustment, [
            ['item_id' => $raw->id, 'qty' => '2', 'uom_id' => $raw->base_uom_id, 'direction' => 'loss', 'from_location_id' => $this->stock->id],
        ]), $approver);
        $scrap = $this->approved($this->draft(DocumentType::Scrap, [
            ['item_id' => $raw->id, 'qty' => '1', 'uom_id' => $raw->base_uom_id],
        ], ['from_location_id' => $this->stock->id]), $approver);
        $opening = $this->approved($this->draft(DocumentType::OpeningBalance, [
            ['item_id' => $raw->id, 'qty' => '5', 'uom_id' => $raw->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '10'],
        ]), $approver);

        $expect = [
            [$receipt, '1150', '2110', '100.0000'],
            [$fgReceipt, '1140', '2110', '200.0000'],
            [$delivery, '5100', '1140', '40.0000'],
            [$gain, '1150', '5190', '10.0000'],
            [$loss, '5190', '1150', '20.0000'],
            [$scrap, '5191', '1150', '10.0000'],
            [$opening, '1150', '3900', '50.0000'],
        ];

        foreach ($expect as [$document, $debit, $credit, $amount]) {
            $entry = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->sole();
            $this->assertSame([$debit, $credit, $amount], [$entry->debit_account, $entry->credit_account, $entry->amount], $document->number);
            $this->assertSame(StockMove::query()->where('document_id', $document->id)->sole()->id, $entry->stock_move_id);
        }

        $this->assertLedgerReconciles($raw);
        $this->assertLedgerReconciles($good);
    }

    // ---- Reversals ------------------------------------------------------------------------------

    public function test_reversing_a_partly_consumed_receipt_never_leaves_a_negative_average(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $second = $this->receive($item, '10', '30');
        $this->deliver($item, '8');

        app(PostingService::class)->reverse($second, $this->manager, 'rev-1');

        $valuation = $this->valuation($item);
        $this->assertSame('2.0000', $valuation->qty_on_hand);
        $this->assertSame('0.0000', $valuation->total_value);
        $this->assertSame('0.000000', $valuation->average_cost);
        // The GRNI mirror is exact; the 60.00 the consumed units over-absorbed comes back through 5190.
        $this->assertDatabaseHas('inventory_journal_entries', ['debit_account' => '2110', 'credit_account' => '1150', 'amount' => '300.0000']);
        $this->assertDatabaseHas('inventory_journal_entries', ['debit_account' => '1150', 'credit_account' => '5190', 'amount' => '60.0000']);
        $this->assertLedgerReconciles($item);
    }

    public function test_reversing_a_receipt_to_zero_stock_clears_the_value_through_the_journal(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $second = $this->receive($item, '10', '30');
        $this->deliver($item, '10');

        $reversal = app(PostingService::class)->reverse($second, $this->manager, 'rev-1');

        $this->assertSame('0.0000', $this->valuation($item)->qty_on_hand);
        $this->assertSame('0.0000', $this->valuation($item)->total_value);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $reversal->id, 'debit_account' => '1150', 'credit_account' => '5190', 'amount' => '100.0000']);
        $this->assertLedgerReconciles($item);
    }

    public function test_a_reversal_mirrors_every_line_of_a_multi_line_document_exactly(): void
    {
        $a = Item::factory()->create();
        $b = Item::factory()->create();
        $receipt = $this->postDocument($this->draft(DocumentType::Receipt, [
            ['item_id' => $a->id, 'qty' => '4', 'uom_id' => $a->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '2.5'],
            ['item_id' => $b->id, 'qty' => '7', 'uom_id' => $b->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1.1'],
        ]));

        $reversal = app(PostingService::class)->reverse($receipt, $this->manager, 'rev-1');

        $original = StockMove::query()->where('document_id', $receipt->id)->orderBy('item_id')->get();
        $mirror = StockMove::query()->where('document_id', $reversal->id)->orderBy('item_id')->get();
        $this->assertCount(2, $mirror);

        foreach ($original as $index => $move) {
            $this->assertSame([$move->item_id, $move->qty_base, $move->unit_cost, $move->total_cost, $move->to_location_id, $move->from_location_id],
                [$mirror[$index]->item_id, $mirror[$index]->qty_base, $mirror[$index]->unit_cost, $mirror[$index]->total_cost, $mirror[$index]->from_location_id, $mirror[$index]->to_location_id]);
        }

        $this->assertSame('0.0000', $this->sumJournal($a, debit: '1150', document: $receipt)->minus($this->sumJournal($a, credit: '1150', document: $reversal))->__toString());
        $this->assertSame('0.0000', $this->onHand($a));
        $this->assertSame('0.0000', $this->onHand($b));
        $this->assertLedgerReconciles($a);
        $this->assertLedgerReconciles($b);
    }

    public function test_a_lot_receipt_cannot_be_reversed_after_use_even_with_negative_stock_on(): void
    {
        $this->features(on: [Feature::NegativeStock, Feature::Lots]);
        $item = Item::factory()->lotTracked()->create();
        $receipt = $this->receive($item, '5', '10', null, 'L-1');
        $this->deliver($item, '2', null, (int) $receipt->lines()->value('lot_id'));

        $this->expectException(InsufficientStockException::class);
        app(PostingService::class)->reverse($receipt, $this->manager, 'rev-1');
    }

    public function test_serial_items_never_go_negative_even_with_the_feature_on(): void
    {
        $this->features(on: [Feature::NegativeStock]);
        $item = Item::factory()->serialTracked()->create();

        $this->expectException(InsufficientStockException::class);
        $this->postDocument($this->draft(DocumentType::Delivery, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'from_location_id' => $this->stock->id, 'serial_no' => 'SN-404',
        ]], ['partner_name' => 'Customer A']));
    }

    public function test_negative_stock_is_recosted_when_stock_comes_back(): void
    {
        $this->features(on: [Feature::NegativeStock]);
        $item = Item::factory()->create();
        $this->receive($item, '1', '10');
        $this->deliver($item, '6');
        $this->assertSame('-50.0000', $this->valuation($item)->total_value);

        $this->receive($item, '10', '12');

        $valuation = $this->valuation($item);
        $this->assertSame('5.0000', $valuation->qty_on_hand);
        $this->assertSame('12.000000', $valuation->average_cost);
        $this->assertSame('60.0000', $valuation->total_value);
        $this->assertDatabaseHas('inventory_journal_entries', ['debit_account' => '5190', 'credit_account' => '1150', 'amount' => '10.0000']);
        $this->assertLedgerReconciles($item);
    }

    // ---- Immutability ---------------------------------------------------------------------------

    public function test_stock_moves_and_journal_rows_refuse_query_builder_rewrites(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '1', '1');
        $attempts = [
            fn () => StockMove::query()->update(['qty_base' => '99']),
            fn () => StockMove::query()->where('item_id', $item->id)->delete(),
            fn () => InventoryJournalEntry::query()->update(['amount' => '99']),
            fn () => InventoryJournalEntry::query()->update(['status' => 'posted', 'debit_account' => '9999']),
            fn () => InventoryJournalEntry::query()->delete(),
            fn () => InventoryJournalEntry::query()->firstOrFail()->update(['amount' => '99']),
            fn () => InventoryJournalEntry::query()->firstOrFail()->delete(),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                $attempt();
                $this->fail("Rewrite {$index} was allowed.");
            } catch (LogicException) {
                // expected
            }
        }

        $this->assertSame('1.0000', StockMove::query()->sole()->qty_base);
        $entry = InventoryJournalEntry::query()->sole();
        $this->assertSame('1.0000', $entry->amount);

        // The GL module may still mark a row posted.
        $entry->update(['status' => 'posted']);
        $this->assertSame('posted', $entry->fresh()?->status->value);
    }

    public function test_posted_documents_and_their_lines_are_read_only_on_the_model(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '5', '10');
        $line = $receipt->lines()->firstOrFail();
        $attempts = [
            function () use ($receipt): void {
                $fresh = $receipt->fresh() ?? $receipt;
                $fresh->posting_date = now()->subYear();
                $fresh->save();
            },
            fn () => ($receipt->fresh() ?? $receipt)->delete(),
            fn () => $line->update(['qty' => '50']),
            fn () => $line->delete(),
        ];

        foreach ($attempts as $index => $attempt) {
            try {
                $attempt();
                $this->fail("Change {$index} to a posted document was allowed.");
            } catch (LogicException) {
                // expected
            }
        }

        $this->assertSame('5.0000', $receipt->lines()->value('qty'));
        $reversal = app(PostingService::class)->reverse($receipt, $this->manager, 'rev-1');
        $this->assertSame($reversal->id, $receipt->fresh()?->reversed_by_id);
    }

    // ---- Idempotency ----------------------------------------------------------------------------

    public function test_a_key_used_for_one_document_is_refused_for_another(): void
    {
        $item = Item::factory()->create();
        $first = $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']]);
        $second = $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']]);
        $this->postDocument($first, null, 'shared-key');

        try {
            $this->postDocument($second, null, 'shared-key');
            $this->fail('A key was reused for another document.');
        } catch (DocumentStateException $exception) {
            $this->assertSame('idempotency_key', $exception->field());
        }

        try {
            app(PostingService::class)->reverse($first, $this->clerk, 'shared-key');
            $this->fail('A key was reused for another action.');
        } catch (DocumentStateException $exception) {
            $this->assertSame('idempotency_key', $exception->field());
        }

        $this->assertSame(DocumentStatus::Draft, $second->fresh()?->status);
        $this->assertNull($first->fresh()?->reversed_by_id);
        $this->assertSame('1.0000', $this->onHand($item));
    }

    public function test_a_repeated_reverse_request_returns_the_original_reversal(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '3', '1');

        $this->actingAs($this->clerk)->post(route('inventory.documents.reverse', $receipt), ['idempotency_key' => 'rev-k'])->assertSessionHasNoErrors();
        $reversal = StockDocument::query()->where('reversal_of_id', $receipt->id)->sole();
        $this->actingAs($this->clerk)->post(route('inventory.documents.reverse', $receipt), ['idempotency_key' => 'rev-k'])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('inventory.documents.show', $reversal);

        $this->assertSame(1, StockDocument::query()->where('reversal_of_id', $receipt->id)->count());
        $this->assertSame('0.0000', $this->onHand($item));
    }

    // ---- Frozen date ----------------------------------------------------------------------------

    public function test_the_freeze_date_before_on_and_after(): void
    {
        $item = Item::factory()->create();
        $this->freezeUntil(now()->subDays(3)->toDateString());
        $backdater = $this->userWith(['inventory.items.view', 'inventory.documents.post', 'inventory.backdate']);

        foreach ([4 => false, 3 => false, 2 => true, 0 => true] as $daysAgo => $open) {
            $receipt = $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']], [
                'posting_date' => now()->subDays($daysAgo)->toDateString(),
            ]);

            try {
                $this->postDocument($receipt, $this->clerk);
                $this->assertTrue($open, "{$daysAgo} days ago should be frozen.");
            } catch (PostingDateException) {
                $this->assertFalse($open, "{$daysAgo} days ago should be open.");
                $this->assertSame(DocumentStatus::Posted, $this->postDocument($receipt, $backdater)->status);
            }
        }

        $this->assertSame('4.0000', $this->onHand($item));
    }

    public function test_a_reversal_is_dated_today_so_a_past_freeze_does_not_block_it(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->postDocument($this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']], [
            'posting_date' => now()->subDays(10)->toDateString(),
        ]));
        $this->freezeUntil(now()->subDays(5)->toDateString());

        $reversal = app(PostingService::class)->reverse($receipt, $this->clerk, 'rev-1');

        $this->assertSame(now()->toDateString(), $reversal->posting_date->toDateString());
        $this->assertSame(now()->toDateString(), StockMove::query()->where('document_id', $reversal->id)->sole()->posted_at->toDateString());
    }

    public function test_a_freeze_in_the_future_blocks_todays_reversal_without_backdate(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '1', '1');
        $this->freezeUntil(now()->addDays(5)->toDateString());

        try {
            app(PostingService::class)->reverse($receipt, $this->clerk, 'rev-1');
            $this->fail('A reversal inside the freeze was allowed.');
        } catch (PostingDateException) {
            $this->assertNull($receipt->fresh()?->reversed_by_id);
        }

        $backdater = $this->userWith(['inventory.items.view', 'inventory.documents.post', 'inventory.backdate']);
        $this->assertSame(DocumentStatus::Posted, app(PostingService::class)->reverse($receipt, $backdater, 'rev-2')->status);
    }

    // ---- Separation of duties and audit stamps ---------------------------------------------------

    public function test_a_creator_holding_every_permission_cannot_approve_adjustments_scrap_or_opening_balances(): void
    {
        $this->features(on: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $admin = User::factory()->admin()->create();
        $documents = [
            $this->draft(DocumentType::Adjustment, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'direction' => 'loss', 'from_location_id' => $this->stock->id]], [], $admin),
            $this->draft(DocumentType::Scrap, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id]], ['from_location_id' => $this->stock->id], $admin),
            app(DocumentService::class)->createOpeningBalance($this->openingImport($item, $admin), $admin),
        ];

        foreach ($documents as $document) {
            if ($document->isDraft()) {
                app(DocumentService::class)->submit($document, $admin);
            }

            $this->actingAs($admin)->post(route('inventory.documents.approve', $document), ['idempotency_key' => (string) Str::uuid()])->assertForbidden();

            try {
                app(DocumentService::class)->approve($document->fresh() ?? $document, $admin, (string) Str::uuid());
                $this->fail("{$document->number} was approved by its creator.");
            } catch (AuthorizationException) {
                $this->assertSame(DocumentStatus::ForApproval, $document->fresh()?->status);
            }
        }

        $this->assertSame(0, StockMove::query()->whereIn('document_id', array_map(fn (StockDocument $d): int => $d->id, $documents))->count());
    }

    public function test_whoever_edited_or_submitted_a_document_cannot_approve_it(): void
    {
        $this->features(on: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $editor = User::factory()->withRole('inventory_manager')->create();
        $line = ['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id];
        $scrap = $this->draft(DocumentType::Scrap, [$line], ['from_location_id' => $this->stock->id]);

        app(DocumentService::class)->updateDraft($scrap, $editor, [
            'posting_date' => now()->toDateString(), 'from_location_id' => $this->stock->id, 'lines' => [[...$line, 'qty' => '9']],
        ]);
        app(DocumentService::class)->submit($scrap, $this->clerk);

        $this->actingAs($editor)->post(route('inventory.documents.approve', $scrap), ['idempotency_key' => 'k-1'])->assertForbidden();
        $this->actingAs($editor)->get(route('inventory.documents.show', $scrap))->assertInertia(fn (AssertableInertia $page) => $page->where('can.approve', false));

        $submitted = $this->draft(DocumentType::Scrap, [$line], ['from_location_id' => $this->stock->id]);
        app(DocumentService::class)->submit($submitted, $editor);
        $this->actingAs($editor)->post(route('inventory.documents.approve', $submitted), ['idempotency_key' => 'k-2'])->assertForbidden();

        $this->assertSame(DocumentStatus::ForApproval, $scrap->fresh()?->status);
        $this->assertSame(DocumentStatus::ForApproval, $submitted->fresh()?->status);
        $this->assertSame('10.0000', $this->onHand($item));

        $other = User::factory()->withRole('inventory_manager')->create();
        $this->actingAs($other)->post(route('inventory.documents.approve', $scrap), ['idempotency_key' => 'k-3'])->assertSessionHasNoErrors();
        $this->assertSame(DocumentStatus::Posted, $scrap->fresh()?->status);
        $this->assertSame('1.0000', $this->onHand($item));
    }

    public function test_every_document_action_is_stamped_with_its_user(): void
    {
        $this->features(on: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $approver = User::factory()->withRole('inventory_manager')->create();

        $this->actingAs($this->clerk)->post(route('inventory.documents.store'), [
            'doc_type' => 'scrap', 'posting_date' => now()->toDateString(), 'from_location_id' => $this->stock->id,
            'lines' => [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id]],
        ])->assertSessionHasNoErrors();
        $scrap = StockDocument::query()->where('doc_type', 'scrap')->sole();
        $this->actingAs($this->clerk)->post(route('inventory.documents.submit', $scrap))->assertSessionHasNoErrors();
        $this->actingAs($approver)->post(route('inventory.documents.approve', $scrap), ['idempotency_key' => 'a-1'])->assertSessionHasNoErrors();
        $this->actingAs($approver)->post(route('inventory.documents.reverse', $scrap), ['idempotency_key' => 'r-1'])->assertSessionHasNoErrors();

        $scrap->refresh();
        $this->assertSame(
            [$this->clerk->id, $this->clerk->id, $approver->id, $approver->id],
            [$scrap->created_by, $scrap->submitted_by, $scrap->approved_by, $scrap->posted_by],
        );
        $this->assertNotNull($scrap->submitted_at);
        $this->assertNotNull($scrap->approved_at);
        $this->assertNotNull($scrap->posted_at);
        $reversal = StockDocument::query()->where('reversal_of_id', $scrap->id)->sole();
        $this->assertSame([$approver->id, $approver->id], [$reversal->created_by, $reversal->posted_by]);
        $this->assertSame([$approver->id], StockMove::query()->where('document_id', $reversal->id)->pluck('created_by')->unique()->values()->all());

        foreach (['created' => $this->clerk, 'submitted' => $this->clerk, 'approved' => $approver, 'posted' => $approver, 'reversed' => $approver] as $event => $user) {
            $this->assertDatabaseHas('activity_log', ['event' => "stock_document.{$event}", 'subject_id' => $scrap->id, 'user_id' => $user->id]);
        }

        $draft = $this->draft(DocumentType::Delivery, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'from_location_id' => $this->stock->id]]);
        $this->actingAs($this->clerk)->post(route('inventory.documents.cancel', $draft))->assertSessionHasNoErrors();
        $this->assertSame($this->clerk->id, $draft->fresh()?->cancelled_by);
        $this->assertDatabaseHas('activity_log', ['event' => 'stock_document.cancelled', 'subject_id' => $draft->id, 'user_id' => $this->clerk->id]);
    }

    // ---- Adjustment gains with a blank cost -------------------------------------------------------

    public function test_a_clerk_can_submit_a_gain_without_a_cost_and_the_approver_sees_the_item_cost(): void
    {
        $this->features(on: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create(['standard_cost' => '7.5']);
        $other = Item::factory()->create();
        $this->receive($other, '10', '4');
        $this->receive($item, '10', '100');

        $this->actingAs($this->clerk)->post(route('inventory.documents.store'), [
            'doc_type' => 'adjustment', 'posting_date' => now()->toDateString(), 'to_location_id' => $this->stock->id,
            'lines' => [
                ['item_id' => $item->id, 'qty' => '4', 'uom_id' => $item->base_uom_id, 'direction' => 'gain', 'unit_cost' => null],
                ['item_id' => $other->id, 'qty' => '2', 'uom_id' => $other->base_uom_id, 'direction' => 'gain', 'unit_cost' => null],
                ['item_id' => $other->id, 'qty' => '1', 'uom_id' => $other->base_uom_id, 'direction' => 'loss', 'from_location_id' => $this->stock->id],
            ],
        ])->assertSessionHasNoErrors();
        $adjustment = StockDocument::query()->where('doc_type', 'adjustment')->sole();
        $this->actingAs($this->clerk)->post(route('inventory.documents.submit', $adjustment))->assertSessionHasNoErrors();

        $message = 'Unit cost missing on 2 line(s); current item cost will be used';
        $this->actingAs($this->clerk)->get(route('inventory.documents.show', $adjustment))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('checks', fn ($checks): bool => collect($checks)->contains(fn (array $check): bool => $check['message'] === $message))
            ->where('document.lines.0.estimated_unit_cost', null)
            ->where('document.lines.0.amount', null));

        $this->actingAs($this->manager)->get(route('inventory.documents.show', $adjustment))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('document.lines.0.estimated_unit_cost', '7.5000')
            ->where('document.lines.0.amount', '30.00')
            ->where('document.lines.1.estimated_unit_cost', '4.0000')
            ->where('document.lines.1.amount', '8.00')
            ->where('document.lines.2.estimated_unit_cost', null));

        $this->actingAs($this->manager)->post(route('inventory.documents.approve', $adjustment), ['idempotency_key' => 'a-1'])->assertSessionHasNoErrors();

        $this->assertSame(DocumentStatus::Posted, $adjustment->fresh()?->status);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $adjustment->id, 'debit_account' => '1150', 'credit_account' => '5190', 'amount' => '30.0000']);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $adjustment->id, 'debit_account' => '1150', 'credit_account' => '5190', 'amount' => '8.0000']);
        $this->assertSame('11.0000', $this->onHand($other));
        $this->assertLedgerReconciles($item);
        $this->assertLedgerReconciles($other);
    }

    // ---- UoM rounding ---------------------------------------------------------------------------

    public function test_whole_number_units_refuse_fractions_instead_of_rounding_them_away(): void
    {
        $item = Item::factory()->create();
        $case = $this->unitOf($item, 'case7', '7');
        $kgItem = Item::factory()->create(['base_uom_id' => Uom::query()->where('symbol', 'kg')->valueOrFail('id')]);
        $cases = [
            [$item, $item->base_uom_id, '2.4', 'Quantities in pcs take whole numbers.'],
            [$item, $case->id, '0.5', '0.5 case7 is 3.5 pcs; pcs take whole numbers.'],
            [$kgItem, $kgItem->base_uom_id, '1.2345', 'Quantities in kg take at most 3 decimals.'],
        ];

        foreach ($cases as [$subject, $uomId, $qty, $message]) {
            try {
                $this->draft(DocumentType::Receipt, [['item_id' => $subject->id, 'qty' => $qty, 'uom_id' => $uomId, 'to_location_id' => $this->stock->id, 'unit_cost' => '10']]);
                $this->fail("{$qty} was rounded silently.");
            } catch (UomConversionException $exception) {
                $this->assertSame($message, $exception->getMessage());
                $this->assertSame('lines.0.qty', $exception->field());
            }
        }

        $ok = $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '2', 'uom_id' => $case->id, 'to_location_id' => $this->stock->id, 'unit_cost' => '70']]);
        $this->assertSame('14.0000', $ok->lines()->value('qty_base'));
    }

    // ---- Cost visibility ------------------------------------------------------------------------

    public function test_no_cost_or_value_reaches_a_user_without_the_costs_key_on_any_page(): void
    {
        $this->features(on: [Feature::Lots]);
        $item = Item::factory()->create(['standard_cost' => '555.55']);
        $receipt = $this->receive($item, '10', '987.6543');
        $this->deliver($item, '1');
        $draft = $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '123.4567']], [], $this->manager);
        $blank = $this->draft(DocumentType::Receipt, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id]]);
        $urls = [
            route('inventory.overview'),
            route('inventory.items.index'),
            route('inventory.items.show', $item),
            route('inventory.stock.index', ['view' => 'location']),
            route('inventory.stock.index', ['view' => 'item']),
            route('inventory.stock.index', ['view' => 'lot']),
            route('inventory.documents.index'),
            route('inventory.documents.show', $receipt),
            route('inventory.documents.show', $draft),
            route('inventory.documents.show', $blank),
            route('inventory.documents.create'),
            route('inventory.movements.index'),
        ];

        foreach ($urls as $url) {
            $payload = (string) json_encode($this->actingAs($this->clerk)->get($url)->assertOk()->viewData('page'));

            foreach (['987.65', '9,876.5', '9876.5', '8,888.8', '8888.8', '555.55', '123.45'] as $needle) {
                $this->assertStringNotContainsString($needle, $payload, "{$url} leaks {$needle}.");
            }
        }

        // The same pages do carry the figures for someone with the key.
        $payload = (string) json_encode($this->actingAs($this->manager)->get(route('inventory.movements.index'))->viewData('page'));
        $this->assertStringContainsString('9,876.54', $payload);
    }

    // ---- Helpers --------------------------------------------------------------------------------

    private function approved(StockDocument $document, User $approver): StockDocument
    {
        if ($document->isDraft()) {
            app(DocumentService::class)->submit($document, $this->clerk);
        }

        return app(DocumentService::class)->approve($document->fresh() ?? $document, $approver, (string) Str::uuid());
    }

    private function freezeUntil(string $date): void
    {
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = $date;
        $settings->save();
    }

    private function unitOf(Item $item, string $symbol, string $factor): Uom
    {
        $uom = Uom::query()->create([
            'company_id' => $item->company_id,
            'category_id' => Uom::query()->findOrFail($item->base_uom_id)->category_id,
            'name' => ucfirst($symbol),
            'symbol' => $symbol,
            'ratio' => '1',
            'rounding_precision' => 0,
        ]);
        ItemUomConversion::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'uom_id' => $uom->id, 'factor_to_base' => $factor]);

        return $uom;
    }

    private function openingImport(Item $item, User $user): OpeningBalanceImport
    {
        $import = new OpeningBalanceImport([
            'company_id' => Company::current()->id,
            'file_name' => 'opening.csv',
            'balance_date' => now()->toDateString(),
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ]);
        $import->created_by = $user->id;
        $import->save();
        $import->rows()->create(['row_no' => 2, 'sku' => $item->sku, 'location_code' => $this->stock->code, 'qty' => '3', 'unit_cost' => '10', 'item_id' => $item->id, 'location_id' => $this->stock->id]);

        return $import;
    }

    private function sumJournal(Item $item, ?string $debit = null, ?string $credit = null, ?StockDocument $document = null): BigDecimal
    {
        $sum = BigDecimal::zero();
        $entries = InventoryJournalEntry::query()
            ->whereIn('stock_move_id', StockMove::query()->where('item_id', $item->id)->select('id'))
            ->when($document !== null, fn ($query) => $query->where('stock_document_id', $document?->id))
            ->get();

        foreach ($entries as $entry) {
            if (($debit === null || $entry->debit_account === $debit) && ($credit === null || $entry->credit_account === $credit)) {
                $sum = $sum->plus($entry->amount);
            }
        }

        return $sum->toScale(4);
    }

    /** UAT: the inventory GL account and the stock balances both equal the subledger value of the item. */
    private function assertLedgerReconciles(Item $item): void
    {
        $inventory = app(AccountResolver::class)->code($item, AccountRole::Inventory);
        $gl = $this->sumJournal($item, debit: $inventory)->minus($this->sumJournal($item, credit: $inventory));
        $balances = BigDecimal::zero();

        foreach (StockBalance::query()->where('item_id', $item->id)->pluck('value') as $value) {
            $balances = $balances->plus((string) $value);
        }

        $subledger = BigDecimal::of($this->valuation($item)->total_value);
        $this->assertTrue($gl->isEqualTo($subledger), "GL inventory {$gl} ≠ valuation {$subledger} for {$item->sku}.");
        $this->assertTrue($balances->isEqualTo($subledger), "Balances {$balances} ≠ valuation {$subledger} for {$item->sku}.");
    }
}
