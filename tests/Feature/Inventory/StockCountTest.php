<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\CountStatus;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\StockCountService;
use App\Models\Item;
use App\Models\ReasonCode;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockDocument;
use App\Models\StockMove;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class StockCountTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
    }

    private function counts(): StockCountService
    {
        return app(StockCountService::class);
    }

    private function startedCount(): StockCount
    {
        $count = $this->counts()->create($this->clerk, ['name' => 'Cycle count', 'count_type' => 'cycle', 'warehouse_id' => (int) $this->stock->warehouse_id]);

        return $this->counts()->start($count, $this->clerk);
    }

    private function line(StockCount $count, Item $item): StockCountLine
    {
        return StockCountLine::query()->where('stock_count_id', $count->id)->where('item_id', $item->id)->firstOrFail();
    }

    private function reasonId(string $code = 'CNT'): int
    {
        return (int) ReasonCode::query()->where('code', $code)->value('id');
    }

    public function test_the_snapshot_stays_frozen_while_moves_post_during_the_count(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '100', '10');
        $count = $this->startedCount();
        $line = $this->line($count, $item);

        $this->assertSame('100.0000', $line->expected_qty);

        $this->travel(1)->minutes();
        $this->receive($item, '30', '10');
        $this->deliver($item, '5');

        $this->assertSame('100.0000', $line->fresh()?->expected_qty);
        $this->assertTrue($this->counts()->movesSinceSnapshot($count)[$line->id]->isEqualTo(25));

        $this->actingAs($this->clerk)->get(route('inventory.counts.show', $count))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/counts/show')
                ->where('lines.0.expected', '100')
                ->where('lines.0.moves_since', '+25')
                ->where('stats.lines_total', 1));
    }

    public function test_variances_need_a_reason_code_and_uncounted_lines_block_submit(): void
    {
        $a = Item::factory()->create();
        $b = Item::factory()->create();
        $this->receive($a, '10', '5');
        $this->receive($b, '20', '5');
        $count = $this->startedCount();
        $lineA = $this->line($count, $a);

        $this->actingAs($this->clerk)
            ->post(route('inventory.counts.submit', $count), ['lines' => [['id' => $lineA->id, 'counted_qty' => '8']]])
            ->assertSessionHasErrors('lines.1.counted_qty');

        $this->actingAs($this->clerk)
            ->post(route('inventory.counts.submit', $count), ['lines' => [['id' => $lineA->id, 'counted_qty' => '8']], 'uncounted_as_zero' => true])
            ->assertSessionHasErrors('lines.0.reason_code_id');

        $this->assertSame(CountStatus::Counting, $count->fresh()?->status);

        $lineB = $this->line($count, $b);
        $this->actingAs($this->clerk)->post(route('inventory.counts.submit', $count), ['lines' => [
            ['id' => $lineA->id, 'counted_qty' => '8', 'reason_code_id' => $this->reasonId()],
            ['id' => $lineB->id, 'counted_qty' => '20'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(CountStatus::ForApproval, $count->fresh()?->status);
        $this->assertSame('-2.0000', $lineA->fresh()?->variance_qty);
    }

    public function test_the_creator_cannot_approve_and_approval_needs_the_key(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '5');
        $count = $this->startedCount();
        $this->counts()->save($count, $this->clerk, [['id' => $this->line($count, $item)->id, 'counted_qty' => '9', 'reason_code_id' => $this->reasonId()]]);
        $this->counts()->submit($count, $this->clerk);

        $creatorWithKey = $this->userWith(['inventory.items.view', 'inventory.documents.create', 'inventory.counts.approve']);
        $own = $this->counts()->create($creatorWithKey, ['name' => 'Own', 'count_type' => 'cycle', 'warehouse_id' => (int) $this->stock->warehouse_id, 'location_id' => $this->secondLocation()->id]);
        $this->counts()->start($own, $creatorWithKey);
        $this->counts()->submit($own, $creatorWithKey);

        $this->actingAs($creatorWithKey)->post(route('inventory.counts.approve', $own), ['idempotency_key' => 'own'])->assertForbidden();
        $this->actingAs($this->userWith(['inventory.items.view', 'inventory.adjustments.approve']))->post(route('inventory.counts.approve', $count), ['idempotency_key' => 'k1'])->assertForbidden();
        $this->assertSame(CountStatus::ForApproval, $count->fresh()?->status);

        $this->actingAs($this->manager)->post(route('inventory.counts.approve', $count), ['idempotency_key' => 'k2'])->assertSessionHasNoErrors();
        $this->assertSame(CountStatus::Posted, $count->fresh()?->status);
    }

    public function test_approval_posts_one_count_adjustment_with_the_exact_variances_at_moving_average(): void
    {
        $short = Item::factory()->create();
        $over = Item::factory()->create();
        $exact = Item::factory()->create();
        $this->receive($short, '100', '10');
        $this->receive($short, '100', '20');
        $this->receive($over, '50', '4');
        $this->receive($exact, '7', '1');
        $count = $this->startedCount();

        $this->counts()->save($count, $this->clerk, [
            ['id' => $this->line($count, $short)->id, 'counted_qty' => '195', 'reason_code_id' => $this->reasonId('DMG')],
            ['id' => $this->line($count, $over)->id, 'counted_qty' => '53', 'reason_code_id' => $this->reasonId()],
            ['id' => $this->line($count, $exact)->id, 'counted_qty' => '7'],
        ]);
        $this->counts()->submit($count, $this->clerk);
        $count = $this->counts()->approve($count, $this->manager, 'count-approve');

        $documents = StockDocument::query()->where('doc_type', DocumentType::CountAdjustment)->get();
        $this->assertCount(1, $documents);
        $document = $documents->firstOrFail();
        $this->assertSame($document->id, $count->adjustment_document_id);
        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertSame($this->manager->id, $document->approved_by);
        $this->assertCount(2, $document->lines);

        $moves = StockMove::query()->where('document_id', $document->id)->get()->keyBy('item_id');
        $this->assertSame('5.0000', $moves[$short->id]->qty_base);
        $this->assertSame('15.000000', $moves[$short->id]->unit_cost);
        $this->assertSame('75.0000', $moves[$short->id]->total_cost);
        $this->assertSame($this->stock->id, $moves[$short->id]->from_location_id);
        $this->assertSame('3.0000', $moves[$over->id]->qty_base);
        $this->assertSame('12.0000', $moves[$over->id]->total_cost);
        $this->assertSame($this->stock->id, $moves[$over->id]->to_location_id);

        $this->assertSame('195.0000', $this->onHand($short));
        $this->assertSame('53.0000', $this->onHand($over));
        $this->assertSame('15.000000', $this->valuation($short)->average_cost);
        $this->assertSame('4.000000', $this->valuation($over)->average_cost);
    }

    public function test_reject_sends_the_count_back_to_counting(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '5');
        $count = $this->startedCount();
        $this->counts()->save($count, $this->clerk, [['id' => $this->line($count, $item)->id, 'counted_qty' => '10']]);
        $this->counts()->submit($count, $this->clerk);
        $this->assertNotNull($count->fresh()?->submitted_at);

        $this->actingAs($this->manager)->post(route('inventory.counts.reject', $count), ['comment' => 'Recount bin A'])->assertSessionHasNoErrors();

        $this->assertSame(CountStatus::Counting, $count->fresh()?->status);
    }

    public function test_the_index_and_create_pages_render(): void
    {
        $this->startedCount();

        $this->actingAs($this->clerk)->get(route('inventory.counts.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('inventory/counts/index')->has('counts.data', 1));
        $this->actingAs($this->clerk)->get(route('inventory.counts.create'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('inventory/counts/create')->has('warehouses'));
        $this->actingAs($this->clerk)->post(route('inventory.counts.store'), ['name' => 'New', 'count_type' => 'full', 'warehouse_id' => $this->stock->warehouse_id])
            ->assertRedirect();
        $this->assertSame(2, StockCount::query()->count());
    }
}
