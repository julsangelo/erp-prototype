<?php

namespace Tests\Feature\Inventory;

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\OpeningBalanceStatus;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Inventory\PostingService;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\OpeningBalanceImport;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentLifecycleTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
    }

    public function test_a_reversal_mirrors_moves_costs_and_journal(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '100');
        $delivery = $this->deliver($item, '4');

        $reversal = app(PostingService::class)->reverse($delivery, $this->clerk, 'reverse-1');

        $this->assertSame($delivery->number.'-R', $reversal->number);
        $this->assertSame(DocumentStatus::Posted, $reversal->status);
        $this->assertSame($delivery->id, $reversal->reversal_of_id);
        $this->assertSame($reversal->id, $delivery->fresh()?->reversed_by_id);
        $this->assertSame(now()->toDateString(), $reversal->posting_date->toDateString());

        $original = StockMove::query()->where('document_id', $delivery->id)->sole();
        $mirror = StockMove::query()->where('document_id', $reversal->id)->sole();
        $this->assertSame($original->from_location_id, $mirror->to_location_id);
        $this->assertSame($original->to_location_id, $mirror->from_location_id);
        $this->assertSame($original->unit_cost, $mirror->unit_cost);
        $this->assertSame($original->total_cost, $mirror->total_cost);
        $this->assertSame($original->id, $mirror->reversal_of_id);

        $journal = InventoryJournalEntry::query()->where('stock_document_id', $delivery->id)->sole();
        $this->assertDatabaseHas('inventory_journal_entries', [
            'stock_document_id' => $reversal->id,
            'debit_account' => $journal->credit_account,
            'credit_account' => $journal->debit_account,
            'amount' => $journal->amount,
        ]);
        $this->assertSame('10.0000', $this->onHand($item));
        $this->assertSame('1000.0000', $this->valuation($item)->total_value);
        $this->assertSame('100.000000', $this->valuation($item)->average_cost);
        $this->assertDatabaseHas('activity_log', ['event' => 'stock_document.reversed', 'subject_id' => $delivery->id]);
    }

    public function test_a_document_cannot_be_reversed_twice_and_a_reversal_cannot_be_reversed(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '100');
        $reversal = app(PostingService::class)->reverse($receipt, $this->clerk, 'reverse-1');

        try {
            app(PostingService::class)->reverse($receipt->fresh() ?? $receipt, $this->clerk, 'reverse-2');
            $this->fail('A document was reversed twice.');
        } catch (DocumentStateException $exception) {
            $this->assertStringContainsString('already reversed', $exception->getMessage());
        }

        $this->expectException(DocumentStateException::class);
        app(PostingService::class)->reverse($reversal, $this->clerk, 'reverse-3');
    }

    public function test_a_receipt_cannot_be_reversed_after_its_stock_was_used(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '100');
        $this->deliver($item, '7');

        try {
            app(PostingService::class)->reverse($receipt, $this->clerk, 'reverse-1');
            $this->fail('A consumed receipt was reversed.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('3 pcs available, 10 pcs requested', $exception->getMessage());
        }

        $this->assertNull($receipt->fresh()?->reversed_by_id);
        $this->assertSame(0, StockDocument::query()->where('reversal_of_id', $receipt->id)->count());
    }

    public function test_reversing_a_receipt_recomputes_the_average_from_value_over_quantity(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '100');
        $second = $this->receive($item, '10', '200');

        app(PostingService::class)->reverse($second, $this->clerk, 'reverse-1');

        $this->assertSame('10.0000', $this->valuation($item)->qty_on_hand);
        $this->assertSame('1000.0000', $this->valuation($item)->total_value);
        $this->assertSame('100.000000', $this->valuation($item)->average_cost);
    }

    public function test_posted_documents_cannot_be_updated_or_cancelled(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '100');

        $this->actingAs($this->clerk)
            ->put(route('inventory.documents.update', $receipt), [
                'posting_date' => now()->toDateString(),
                'lines' => [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']],
            ])
            ->assertSessionHasErrors('document');

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.cancel', $receipt))
            ->assertSessionHasErrors('document');

        $this->actingAs($this->clerk)
            ->putJson(route('inventory.documents.update', $receipt), [
                'posting_date' => now()->toDateString(),
                'lines' => [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id]],
            ])
            ->assertUnprocessable();

        $viewer = User::factory()->create();
        $this->actingAs($viewer)->post(route('inventory.documents.cancel', $receipt))->assertForbidden();

        $this->assertSame(DocumentStatus::Posted, $receipt->fresh()?->status);
        $this->assertSame(1, $receipt->lines()->count());
        $this->assertSame('10.0000', $receipt->lines()->value('qty'));
    }

    public function test_drafts_can_be_edited_and_cancelled_by_their_creator(): void
    {
        $item = Item::factory()->create();

        $this->actingAs($this->clerk)->post(route('inventory.documents.store'), [
            'doc_type' => 'receipt',
            'posting_date' => now()->toDateString(),
            'partner_name' => 'Golden Grains',
            'to_location_id' => $this->stock->id,
            'lines' => [['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10']],
        ])->assertSessionHasNoErrors();

        $draft = StockDocument::query()->latest('id')->firstOrFail();
        $this->assertSame(DocumentStatus::Draft, $draft->status);
        $this->assertSame('5.0000', $draft->lines()->value('qty_base'));

        $this->actingAs($this->clerk)->put(route('inventory.documents.update', $draft), [
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [
                ['item_id' => $item->id, 'qty' => '7', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10'],
                ['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'unit_cost' => '11'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('inventory.documents.show', $draft);

        $this->assertSame(2, $draft->lines()->count());

        $this->actingAs($this->clerk)->post(route('inventory.documents.cancel', $draft))->assertSessionHasNoErrors();
        $this->assertSame(DocumentStatus::Cancelled, $draft->fresh()?->status);
        $this->assertSame(0, StockMove::query()->count());
    }

    public function test_a_user_who_cannot_see_costs_keeps_the_hidden_costs_when_editing(): void
    {
        $item = Item::factory()->create();
        $draft = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '12.5',
        ]], [], $this->manager);
        $lineId = (int) $draft->lines()->value('id');

        $this->actingAs($this->clerk)->put(route('inventory.documents.update', $draft), [
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [['id' => $lineId, 'item_id' => $item->id, 'qty' => '6', 'uom_id' => $item->base_uom_id, 'unit_cost' => null]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('6.0000', $draft->lines()->value('qty'));
        $this->assertSame('12.500000', $draft->lines()->value('unit_cost'));
    }

    public function test_posting_on_or_before_the_freeze_needs_backdate_permission(): void
    {
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = now()->subDays(5)->toDateString();
        $settings->save();
        $item = Item::factory()->create();
        $receipt = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1',
        ]], ['posting_date' => now()->subDays(5)->toDateString()]);

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $receipt), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors(['posting_date' => 'Posting date is on or before the stock freeze ('.now()->subDays(5)->format('d M Y').'). Use a later date or ask someone with back-dating permission to post it.']);
        $this->assertSame(0, StockMove::query()->count());

        $backdater = $this->userWith(['inventory.items.view', 'inventory.documents.post', 'inventory.backdate']);
        $this->actingAs($backdater)
            ->post(route('inventory.documents.post', $receipt), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('inventory.documents.show', $receipt);

        $this->assertSame(DocumentStatus::Posted, $receipt->fresh()?->status);
    }

    public function test_future_posting_dates_are_refused(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1',
        ]], ['posting_date' => now()->addDay()->toDateString()]);

        $this->actingAs($this->manager)
            ->post(route('inventory.documents.post', $receipt), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors(['posting_date' => 'The posting date cannot be in the future.']);

        $this->assertSame(DocumentStatus::Draft, $receipt->fresh()?->status);
    }

    public function test_post_requires_an_idempotency_key(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1',
        ]]);

        $this->actingAs($this->clerk)->post(route('inventory.documents.post', $receipt))->assertSessionHasErrors('idempotency_key');

        $key = (string) Str::uuid();
        $this->actingAs($this->clerk)->post(route('inventory.documents.post', $receipt), ['idempotency_key' => $key])->assertSessionHasNoErrors();
        $this->actingAs($this->clerk)->post(route('inventory.documents.post', $receipt), ['idempotency_key' => $key])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('inventory.documents.show', $receipt);

        $this->assertSame(1, StockMove::query()->count());
    }

    public function test_separation_of_duties_on_approval(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '20');
        $creator = $this->manager;
        $scrap = $this->draft(DocumentType::Scrap, [[
            'item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id,
        ]], ['from_location_id' => $this->stock->id], $creator);

        $this->actingAs($creator)->post(route('inventory.documents.submit', $scrap))->assertSessionHasNoErrors();
        $this->assertSame(DocumentStatus::ForApproval, $scrap->fresh()?->status);

        $this->actingAs($creator)
            ->post(route('inventory.documents.approve', $scrap), ['idempotency_key' => (string) Str::uuid()])
            ->assertForbidden();

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.approve', $scrap), ['idempotency_key' => (string) Str::uuid()])
            ->assertForbidden();

        $this->assertSame(DocumentStatus::ForApproval, $scrap->fresh()?->status);

        $approver = User::factory()->withRole('inventory_manager')->create();
        $this->actingAs($approver)
            ->post(route('inventory.documents.approve', $scrap), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('inventory.documents.show', $scrap);

        $scrap->refresh();
        $this->assertSame(DocumentStatus::Posted, $scrap->status);
        $this->assertSame($approver->id, $scrap->approved_by);
        $this->assertSame('8.0000', $this->onHand($item));
        $this->assertDatabaseHas('activity_log', ['event' => 'stock_document.approved', 'subject_id' => $scrap->id]);
    }

    public function test_the_service_refuses_an_approval_by_the_creator(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '20');
        $scrap = $this->draft(DocumentType::Scrap, [[
            'item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id,
        ]], ['from_location_id' => $this->stock->id], $this->manager);
        app(DocumentService::class)->submit($scrap, $this->manager);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('The person who created this document cannot approve it.');

        app(DocumentService::class)->approve($scrap, $this->manager, 'approve-1');
    }

    public function test_an_opening_balance_import_posts_one_document_through_approval(): void
    {
        $this->features(on: [Feature::Lots, Feature::Expiry]);
        $flour = Item::factory()->lotTracked(true)->create(['sku' => 'RM-FLOUR']);
        $salt = Item::factory()->create(['sku' => 'RM-SALT']);
        $import = new OpeningBalanceImport([
            'company_id' => Company::current()->id,
            'file_name' => 'opening.csv',
            'balance_date' => now()->subDay()->toDateString(),
            'warehouse_id' => $this->stock->warehouse_id,
            'counter_account' => '3900',
        ]);
        $import->created_by = $this->manager->id;
        $import->save();
        $import->rows()->create(['row_no' => 2, 'sku' => 'RM-FLOUR', 'location_code' => 'MAIN/STOCK', 'lot_no' => 'OB-1', 'expiry_date' => now()->addMonths(3)->toDateString(), 'qty' => '100', 'unit_cost' => '40', 'item_id' => $flour->id, 'location_id' => $this->stock->id]);
        $import->rows()->create(['row_no' => 3, 'sku' => 'RM-SALT', 'location_code' => 'MAIN/STOCK', 'qty' => '20', 'unit_cost' => '15', 'item_id' => $salt->id, 'location_id' => $this->stock->id, 'issues' => [['column' => 'unit_cost', 'level' => 'warning', 'message' => 'Check the cost.']]]);

        $document = app(DocumentService::class)->createOpeningBalance($import, $this->manager);

        $this->assertStringStartsWith('OB-', $document->number);
        $this->assertSame(DocumentType::OpeningBalance, $document->doc_type);
        $this->assertSame(DocumentStatus::ForApproval, $document->status);
        $this->assertSame(OpeningBalanceStatus::Posted, $import->fresh()?->status);
        $this->assertSame($document->id, $import->fresh()?->document_id);
        $this->assertSame(0, StockMove::query()->count());

        $this->actingAs($this->manager)
            ->post(route('inventory.documents.approve', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertForbidden();

        $approver = User::factory()->admin()->create();
        $this->actingAs($approver)
            ->post(route('inventory.documents.approve', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        $this->assertSame(DocumentStatus::Posted, $document->fresh()?->status);
        $this->assertSame('20.0000', $this->onHand($salt));
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $document->id, 'debit_account' => '1150', 'credit_account' => '3900', 'amount' => '4000.0000']);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $document->id, 'credit_account' => '3900', 'amount' => '300.0000']);
        $this->assertDatabaseHas('lots', ['item_id' => $flour->id, 'lot_no' => 'OB-1']);
    }

    public function test_opening_balance_documents_cannot_be_posted_without_approval(): void
    {
        $item = Item::factory()->create();
        $document = $this->draft(DocumentType::OpeningBalance, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1',
        ]], [], $this->manager);

        $this->expectException(DocumentStateException::class);
        $this->postDocument($document, $this->manager);
    }

    public function test_an_import_with_errors_cannot_be_posted(): void
    {
        $import = new OpeningBalanceImport([
            'company_id' => Company::current()->id,
            'file_name' => 'bad.csv',
            'balance_date' => now()->toDateString(),
            'warehouse_id' => $this->stock->warehouse_id,
        ]);
        $import->save();
        $import->rows()->create(['row_no' => 2, 'sku' => 'NOPE', 'qty' => '1', 'issues' => [['column' => 'sku', 'level' => 'error', 'message' => 'Unknown SKU.']]]);

        $this->expectExceptionMessage('Row 2 has errors');

        app(DocumentService::class)->createOpeningBalance($import, $this->manager);
    }

    public function test_numbers_are_sequential_per_prefix_and_year(): void
    {
        $item = Item::factory()->create();
        $year = now()->year;

        $first = $this->receive($item, '1', '1');
        $second = $this->receive($item, '1', '1');
        $delivery = $this->deliveryDraft($item, '1');

        $this->assertSame("GR-{$year}-0001", $first->number);
        $this->assertSame("GR-{$year}-0002", $second->number);
        $this->assertSame("GI-{$year}-0001", $delivery->number);
    }
}
