<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Events\StockDocumentReversed;
use App\Inventory\PostingService;
use App\Models\Item;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * stock_document_lines.purchase_order_line_id is owned by Purchasing; these tests add it the way its migration does.
 */
class PurchaseOrderLinkTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasColumn('stock_document_lines', 'purchase_order_line_id')) {
            Schema::table('stock_document_lines', function (Blueprint $table): void {
                $table->unsignedBigInteger('purchase_order_line_id')->nullable();
            });
        }

        $this->setUpInventory();
    }

    public function test_create_draft_keeps_the_purchase_order_line_link(): void
    {
        $item = Item::factory()->create();

        $draft = $this->linkedReceipt($item, 501);

        $this->assertSame(501, $this->linkOf($draft->lines()->firstOrFail()));
    }

    public function test_an_inventory_ui_edit_carries_the_link_over_by_line_id(): void
    {
        $item = Item::factory()->create();
        $draft = $this->linkedReceipt($item, 501);
        $lineId = (int) $draft->lines()->value('id');

        $this->actingAs($this->manager)->put(route('inventory.documents.update', $draft), [
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [
                ['id' => $lineId, 'item_id' => $item->id, 'qty' => '8', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10'],
                ['id' => null, 'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10'],
            ],
        ])->assertSessionHasNoErrors();

        $lines = $draft->lines()->orderBy('line_no')->get();
        $this->assertCount(2, $lines);
        $this->assertSame('8.0000', $lines[0]->qty);
        $this->assertSame(501, $this->linkOf($lines[0]));
        $this->assertNull($this->linkOf($lines[1]));
    }

    public function test_a_client_sent_purchase_order_line_id_is_ignored(): void
    {
        $item = Item::factory()->create();

        $this->actingAs($this->manager)->post(route('inventory.documents.store'), [
            'doc_type' => 'receipt',
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10', 'purchase_order_line_id' => 777]],
        ])->assertSessionHasNoErrors();

        $created = StockDocument::query()->latest('id')->firstOrFail();
        $this->assertNull($this->linkOf($created->lines()->firstOrFail()));

        $draft = $this->linkedReceipt($item, 501);
        $lineId = (int) $draft->lines()->value('id');

        $this->actingAs($this->manager)->put(route('inventory.documents.update', $draft), [
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [
                ['id' => $lineId, 'item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10', 'purchase_order_line_id' => 999],
                ['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10', 'purchase_order_line_id' => 998],
            ],
        ])->assertSessionHasNoErrors();

        $lines = $draft->lines()->orderBy('line_no')->get();
        $this->assertSame(501, $this->linkOf($lines[0]));
        $this->assertNull($this->linkOf($lines[1]));
    }

    public function test_a_line_id_of_another_document_is_refused(): void
    {
        $item = Item::factory()->create();
        $other = $this->linkedReceipt($item, 501);
        $draft = $this->linkedReceipt($item, 502);

        $this->actingAs($this->manager)->put(route('inventory.documents.update', $draft), [
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [['id' => (int) $other->lines()->value('id'), 'item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10']],
        ])->assertSessionHasErrors('lines.0.id');

        $this->assertSame(502, $this->linkOf($draft->lines()->firstOrFail()));
        $this->assertSame('10.0000', $draft->lines()->value('qty'));
    }

    public function test_a_reversal_copies_the_link_from_the_original_lines(): void
    {
        // The PO line id is fake: keep Purchasing's posting listeners (which validate the link) out of this test.
        Event::fake([StockDocumentPosted::class, StockDocumentReversed::class]);
        $item = Item::factory()->create();
        $receipt = $this->postDocument($this->linkedReceipt($item, 501));

        $reversal = app(PostingService::class)->reverse($receipt, $this->manager, (string) Str::uuid());

        $this->assertSame($receipt->id, $reversal->reversal_of_id);
        $this->assertSame(501, $this->linkOf($reversal->lines()->firstOrFail()));
    }

    public function test_a_vendor_return_keeps_the_link_through_post_and_reversal(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $return = $this->draft(DocumentType::VendorReturn, [[
            'item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10', 'purchase_order_line_id' => 601,
        ]], ['from_location_id' => $this->stock->id], $this->manager);

        $posted = $this->postDocument($return);
        $reversal = app(PostingService::class)->reverse($posted, $this->manager, (string) Str::uuid());

        $this->assertSame(601, $this->linkOf($posted->lines()->firstOrFail()));
        $this->assertSame(601, $this->linkOf($reversal->lines()->firstOrFail()));
    }

    private function linkedReceipt(Item $item, int $poLineId): StockDocument
    {
        return $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id,
            'unit_cost' => '10', 'purchase_order_line_id' => $poLineId,
        ]], [], $this->manager);
    }

    private function linkOf(StockDocumentLine $line): ?int
    {
        $value = $line->fresh()?->getAttribute('purchase_order_line_id');

        return $value === null ? null : (int) $value;
    }
}
