<?php

namespace Tests\Feature\Inventory;

use App\Inventory\DocumentService;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Events\StockDocumentReversed;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\PostingService;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemValuation;
use App\Models\Location;
use App\Models\Lot;
use App\Models\PostingRequest;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DropshipTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // stock_document_lines.purchase_order_line_id belongs to Purchasing; added the way its migration does.
        if (! Schema::hasColumn('stock_document_lines', 'purchase_order_line_id')) {
            Schema::table('stock_document_lines', function (Blueprint $table): void {
                $table->unsignedBigInteger('purchase_order_line_id')->nullable();
            });
        }

        $this->setUpInventory();
        $this->withoutVite();
    }

    public function test_a_delivery_moves_supplier_to_customer_and_books_clearing_against_grni_without_touching_stock(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '7');
        $valuationBefore = $this->valuation($item)->only(['qty_on_hand', 'total_value', 'average_cost']);
        $balancesBefore = StockBalance::query()->count();
        $layersBefore = CostLayer::query()->count();

        $document = $this->postDocument($this->dropship($item, '4', '12.5'));

        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertStringStartsWith('DS-'.now()->year.'-', $document->number);
        $move = StockMove::query()->where('document_id', $document->id)->sole();
        $this->assertSame(Location::system(LocationType::Supplier)->id, $move->from_location_id);
        $this->assertSame(Location::system(LocationType::Customer)->id, $move->to_location_id);
        $this->assertSame('4.0000', $move->qty_base);
        $this->assertSame('12.500000', $move->unit_cost);
        $this->assertSame('50.0000', $move->total_cost);

        // No stock, valuation or cost layer change.
        $this->assertSame($valuationBefore, $this->valuation($item)->only(['qty_on_hand', 'total_value', 'average_cost']));
        $this->assertSame($balancesBefore, StockBalance::query()->count());
        $this->assertSame($layersBefore, CostLayer::query()->count());
        $this->assertSame('10.0000', $this->onHand($item));

        $entry = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->sole();
        $this->assertSame(['2115', '2110', '50.0000', $move->id], [$entry->debit_account, $entry->credit_account, $entry->amount, $entry->stock_move_id]);
        $this->assertSame('2115', AccountRole::DropshipClearing->defaultCode());
        $this->assertSame('Drop-ship clearing', config('inventory.accounts.2115'));
    }

    public function test_a_customer_return_books_grni_against_clearing(): void
    {
        $item = Item::factory()->create();

        $document = $this->postDocument($this->dropship($item, '2', '12.5', 'return'));

        $move = StockMove::query()->where('document_id', $document->id)->sole();
        $this->assertSame(Location::system(LocationType::Customer)->id, $move->from_location_id);
        $this->assertSame(Location::system(LocationType::Supplier)->id, $move->to_location_id);
        $entry = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->sole();
        $this->assertSame(['2110', '2115', '25.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
        $this->assertNull(ItemValuation::query()->where('item_id', $item->id)->first());
        $this->assertSame(0, StockBalance::query()->where('item_id', $item->id)->count());
    }

    public function test_the_unit_cost_is_required_and_cannot_be_negative(): void
    {
        $item = Item::factory()->create();

        foreach ([null, '-1'] as $cost) {
            try {
                $this->postDocument($this->dropship($item, '1', $cost));
                $this->fail('A drop-ship line without a valid unit cost was posted.');
            } catch (StockRuleException $exception) {
                $this->assertSame('lines.0.unit_cost', $exception->field());
            }
        }

        $this->assertSame(0, StockMove::query()->count());
    }

    public function test_the_direction_must_be_delivery_or_return(): void
    {
        $item = Item::factory()->create();

        $this->expectException(StockRuleException::class);
        $this->dropship($item, '1', '5', 'sideways');
    }

    public function test_lot_items_record_the_lot_on_the_move_without_a_quant(): void
    {
        $item = Item::factory()->lotTracked(expiry: true)->create();

        $document = $this->postDocument($this->dropship($item, '3', '10', lotNo: 'SUP-LOT-1'));

        $lot = Lot::query()->where('item_id', $item->id)->sole();
        $this->assertSame('SUP-LOT-1', $lot->lot_no);
        $this->assertSame($lot->id, StockMove::query()->where('document_id', $document->id)->sole()->lot_id);
        $this->assertSame(0, StockBalance::query()->where('item_id', $item->id)->count());
    }

    public function test_posting_and_reversal_fire_the_purchasing_events_and_the_reversal_mirrors_move_and_journal(): void
    {
        $item = Item::factory()->create();
        $posted = [];
        $reversed = [];
        Event::listen(StockDocumentPosted::class, function (StockDocumentPosted $event) use (&$posted): void {
            $posted[] = $event->document->id;
        });
        Event::listen(StockDocumentReversed::class, function (StockDocumentReversed $event) use (&$reversed): void {
            $reversed[] = [$event->document->id, $event->original->id];
        });
        $draft = $this->dropship($item, '4', '12.5', poLine: 77);

        $document = $this->postDocument($draft, null, 'ds-key');
        $reversal = app(PostingService::class)->reverse($document, $this->manager, 'ds-rev');

        $this->assertSame([$document->id], $posted);
        $this->assertSame([[$reversal->id, $document->id]], $reversed);
        $this->assertSame(DocumentType::Dropship, $reversal->doc_type);
        $original = StockMove::query()->where('document_id', $document->id)->sole();
        $back = StockMove::query()->where('document_id', $reversal->id)->sole();
        $this->assertSame([$original->to_location_id, $original->from_location_id, $original->total_cost, $original->id], [$back->from_location_id, $back->to_location_id, $back->total_cost, $back->reversal_of_id]);
        $entry = InventoryJournalEntry::query()->where('stock_document_id', $reversal->id)->sole();
        $this->assertSame(['2110', '2115', '50.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
        $this->assertSame(77, $reversal->lines()->sole()->purchase_order_line_id);
        $this->assertSame(77, $document->lines()->sole()->purchase_order_line_id);
        $this->assertSame(0, StockBalance::query()->where('item_id', $item->id)->count());
    }

    public function test_the_frozen_date_applies(): void
    {
        $item = Item::factory()->create();
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = now()->toDateString();
        $settings->save();

        $this->expectException(PostingDateException::class);
        $this->postDocument($this->dropship($item, '1', '5'));
    }

    public function test_posting_is_idempotent_per_key(): void
    {
        $item = Item::factory()->create();
        $draft = $this->dropship($item, '1', '5');

        $first = $this->postDocument($draft, null, 'same-key');
        $again = $this->postDocument($draft, null, 'same-key');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, StockMove::query()->where('document_id', $draft->id)->count());
        $this->assertSame(1, InventoryJournalEntry::query()->where('stock_document_id', $draft->id)->count());
        $this->assertSame(1, PostingRequest::query()->where('idempotency_key', 'same-key')->count());

        $this->expectException(DocumentStateException::class);
        $this->postDocument($this->dropship($item, '1', '5'), null, 'same-key');
    }

    public function test_drop_ship_is_listed_but_cannot_be_created_from_the_inventory_screen(): void
    {
        $this->assertNotContains(DocumentType::Dropship, DocumentType::manual());
        $this->assertContains(DocumentType::Dropship, DocumentType::listed());
        $this->assertSame('Drop-ship', DocumentType::Dropship->label());

        $item = Item::factory()->create();
        $this->actingAs($this->manager)->post(route('inventory.documents.store'), [
            'doc_type' => 'dropship',
            'posting_date' => now()->toDateString(),
            'lines' => [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'unit_cost' => '5']],
        ])->assertSessionHasErrors('doc_type');
        $this->assertSame(0, StockDocument::query()->count());

        $document = $this->postDocument($this->dropship($item, '1', '5'));
        $this->actingAs($this->manager)->get(route('inventory.documents.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('types', fn ($types): bool => collect($types)->contains(fn ($type): bool => $type['value'] === 'dropship' && $type['label'] === 'Drop-ship')));
        $this->actingAs($this->manager)->get(route('inventory.documents.show', $document))->assertOk();
    }

    private function dropship(Item $item, string $qty, ?string $cost, string $direction = 'delivery', ?string $lotNo = null, ?int $poLine = null): StockDocument
    {
        return app(DocumentService::class)->createDraft($this->clerk, DocumentType::Dropship, [
            'posting_date' => now()->toDateString(),
            'direction' => $direction,
            'partner_name' => 'Customer A',
            'lines' => [[
                'item_id' => $item->id,
                'qty' => $qty,
                'uom_id' => $item->base_uom_id,
                'unit_cost' => $cost,
                'lot_no' => $lotNo,
                'purchase_order_line_id' => $poLine,
            ]],
        ]);
    }
}
