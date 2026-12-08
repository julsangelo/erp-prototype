<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Events\StockDocumentReversed;
use App\Inventory\PostingService;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\ItemValuation;
use App\Models\StockDocument;
use App\Models\StockMove;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class StockDocumentEventsTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
    }

    public function test_posting_dispatches_stock_document_posted_once_inside_the_transaction(): void
    {
        $item = Item::factory()->create();
        $draft = $this->receiptDraft($item);
        $seen = [];
        Event::listen(StockDocumentPosted::class, function (StockDocumentPosted $event) use (&$seen): void {
            $seen[] = [
                'id' => $event->document->id,
                'status' => $event->document->status,
                'level' => DB::transactionLevel(),
                'moves' => StockMove::query()->where('document_id', $event->document->id)->count(),
                'journals' => InventoryJournalEntry::query()->where('stock_document_id', $event->document->id)->count(),
            ];
        });
        $outside = DB::transactionLevel();

        $this->postDocument($draft, null, 'post-key');
        $this->postDocument($draft, null, 'post-key');

        $this->assertCount(1, $seen);
        $this->assertSame($draft->id, $seen[0]['id']);
        $this->assertSame(DocumentStatus::Posted, $seen[0]['status']);
        $this->assertGreaterThan($outside, $seen[0]['level']);
        $this->assertSame(1, $seen[0]['moves']);
        $this->assertSame(1, $seen[0]['journals']);
    }

    public function test_reversing_dispatches_stock_document_reversed_once_inside_the_transaction(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->postDocument($this->receiptDraft($item));
        $reversed = [];
        $posted = 0;
        Event::listen(StockDocumentPosted::class, function () use (&$posted): void {
            $posted++;
        });
        Event::listen(StockDocumentReversed::class, function (StockDocumentReversed $event) use (&$reversed): void {
            $reversed[] = [
                'reversal' => $event->document->id,
                'reversal_of' => $event->document->reversal_of_id,
                'original' => $event->original->id,
                'reversed_by' => $event->original->reversed_by_id,
                'level' => DB::transactionLevel(),
                'moves' => StockMove::query()->where('document_id', $event->document->id)->count(),
                'journals' => InventoryJournalEntry::query()->where('stock_document_id', $event->document->id)->count(),
            ];
        });
        $outside = DB::transactionLevel();

        $reversal = app(PostingService::class)->reverse($receipt, $this->manager, 'reverse-key');
        app(PostingService::class)->reverse($receipt, $this->manager, 'reverse-key');

        $this->assertCount(1, $reversed);
        $this->assertSame(0, $posted);
        $this->assertSame($reversal->id, $reversed[0]['reversal']);
        $this->assertSame($receipt->id, $reversed[0]['reversal_of']);
        $this->assertSame($receipt->id, $reversed[0]['original']);
        $this->assertSame($reversal->id, $reversed[0]['reversed_by']);
        $this->assertGreaterThan($outside, $reversed[0]['level']);
        $this->assertSame(1, $reversed[0]['moves']);
        $this->assertSame(1, $reversed[0]['journals']);
    }

    public function test_a_throwing_posted_listener_rolls_the_post_back(): void
    {
        $item = Item::factory()->create();
        $draft = $this->receiptDraft($item);
        Event::listen(StockDocumentPosted::class, function (): void {
            throw new RuntimeException('Purchasing could not update the PO.');
        });

        try {
            $this->postDocument($draft, null, 'failing-key');
            $this->fail('The listener exception was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Purchasing could not update the PO.', $exception->getMessage());
        }

        $this->assertSame(DocumentStatus::Draft, $draft->fresh()?->status);
        $this->assertSame(0, StockMove::query()->count());
        $this->assertSame(0, InventoryJournalEntry::query()->count());
        $this->assertSame(0, DB::table('posting_requests')->count());
        $this->assertSame('0.0000', $this->onHand($item));
        $this->assertSame(0, ItemValuation::query()->where('item_id', $item->id)->where('qty_on_hand', '>', 0)->count());
    }

    public function test_a_throwing_reversed_listener_rolls_the_reversal_back(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->postDocument($this->receiptDraft($item));
        Event::listen(StockDocumentReversed::class, function (): void {
            throw new RuntimeException('Listener failed.');
        });

        try {
            app(PostingService::class)->reverse($receipt, $this->manager, 'failing-reverse');
            $this->fail('The listener exception was swallowed.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertNull($receipt->fresh()?->reversed_by_id);
        $this->assertSame(1, StockDocument::query()->count());
        $this->assertSame(1, StockMove::query()->count());
        $this->assertSame('5.0000', $this->onHand($item));
    }

    private function receiptDraft(Item $item): StockDocument
    {
        return $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '10',
        ]]);
    }
}
