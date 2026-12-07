<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\PostingService;
use App\Models\ActivityLog;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StandardCostingTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
    }

    private function standardItem(string $cost = '10'): Item
    {
        return Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => $cost]);
    }

    /** @return list<string> "debit/credit amount" of a document's journals */
    private function journals(StockDocument $document): array
    {
        return InventoryJournalEntry::query()->where('stock_document_id', $document->id)->orderBy('id')->get()
            ->map(fn (InventoryJournalEntry $entry): string => "{$entry->debit_account}/{$entry->credit_account} {$entry->amount}")->all();
    }

    public function test_receipt_posts_at_standard_with_unfavourable_ppv(): void
    {
        $item = $this->standardItem();

        $receipt = $this->receive($item, '100', '12');

        $this->assertSame(['1150/2110 1000.0000', '5180/2110 200.0000'], $this->journals($receipt));
        $this->assertSame('10.000000', StockMove::query()->where('document_id', $receipt->id)->value('unit_cost'));
        $this->assertSame('1000.0000', $this->valuation($item)->total_value);
        $this->assertSame('10.000000', $this->valuation($item)->average_cost);
    }

    public function test_receipt_below_standard_credits_ppv_and_outbound_leaves_at_standard(): void
    {
        $item = $this->standardItem();
        $this->receive($item, '50', '10');
        $receipt = $this->receive($item, '50', '9');

        $this->assertSame(['1150/2110 500.0000', '2110/5180 50.0000'], $this->journals($receipt));
        $this->assertSame('10.000000', $this->valuation($item)->average_cost);

        $delivery = $this->deliver($item, '30');
        $this->assertSame(['5100/1150 300.0000'], $this->journals($delivery));
    }

    public function test_reversal_of_a_standard_receipt_mirrors_the_ppv(): void
    {
        $item = $this->standardItem();
        $receipt = $this->receive($item, '10', '13');

        $reversal = app(PostingService::class)->reverse($receipt, $this->clerk, (string) Str::uuid());

        $this->assertSame(['2110/1150 100.0000', '2110/5180 30.0000'], collect($this->journals($reversal))->sort()->values()->all());
        $this->assertSame('0.0000', $this->valuation($item)->total_value);
    }

    public function test_adjustment_gain_of_a_standard_item_enters_at_standard(): void
    {
        $this->features(off: [Feature::AdjustmentApproval]);
        $item = $this->standardItem('7.5');

        $this->postDocument($this->draft(DocumentType::Adjustment, [[
            'item_id' => $item->id, 'qty' => '4', 'uom_id' => $item->base_uom_id, 'direction' => 'gain',
            'to_location_id' => $this->stock->id, 'unit_cost' => '99',
        ]]));

        $this->assertSame('30.0000', $this->valuation($item)->total_value);
    }

    public function test_standard_item_without_a_standard_cost_cannot_be_posted(): void
    {
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => null]);

        $this->expectException(StockRuleException::class);
        $this->receive($item, '1', '5');
    }

    public function test_changing_the_standard_cost_revalues_stock_on_hand(): void
    {
        $item = $this->standardItem();
        $second = $this->secondLocation();
        $this->receive($item, '30', '10');
        $this->receive($item, '10', '10', $second);
        $this->deliver($item, '5');

        $this->actingAs($this->manager)->put(route('inventory.items.update', $item), $this->itemPayload($item, '12.5'))
            ->assertSessionHasNoErrors();

        $this->assertSame('12.500000', $item->refresh()->standard_cost);
        $this->assertSame('437.5000', $this->valuation($item)->total_value);
        $this->assertSame('12.500000', $this->valuation($item)->average_cost);
        $this->assertSame('312.5000', StockBalance::query()->where('item_id', $item->id)->where('location_id', $this->stock->id)->value('value'));
        $this->assertSame('125.0000', StockBalance::query()->where('item_id', $item->id)->where('location_id', $second->id)->value('value'));
        $this->assertSame(0, CostLayer::query()->where('item_id', $item->id)->where('qty_remaining', '>', 0)->where('unit_cost', '!=', '12.500000')->count());
        $entry = InventoryJournalEntry::query()->where('source_type', $item->getMorphClass())->where('source_id', $item->id)->sole();
        $this->assertSame(['1150', '5189', '87.5000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
        $this->assertTrue(ActivityLog::query()->where('event', 'item.standard_cost_changed')->where('subject_id', $item->id)->exists());

        $this->actingAs($this->manager)->put(route('inventory.items.update', $item), $this->itemPayload($item, '10'))->assertSessionHasNoErrors();
        $last = InventoryJournalEntry::query()->where('source_type', $item->getMorphClass())->latest('id')->firstOrFail();
        $this->assertSame(['5189', '1150', '87.5000'], [$last->debit_account, $last->credit_account, $last->amount]);
        $this->assertSame('350.0000', $this->valuation($item)->total_value);
    }

    public function test_users_without_cost_visibility_cannot_change_the_standard_cost(): void
    {
        $item = $this->standardItem();
        $this->receive($item, '10', '10');
        $editor = $this->userWith(['inventory.items.view', 'inventory.items.manage']);

        $this->actingAs($editor)->put(route('inventory.items.update', $item), $this->itemPayload($item, '20'))->assertSessionHasNoErrors();

        $this->assertSame('10.000000', $item->refresh()->standard_cost);
        $this->assertSame(0, InventoryJournalEntry::query()->where('source_type', $item->getMorphClass())->count());
    }

    public function test_standard_costing_is_selectable_per_item_and_needs_a_standard_cost(): void
    {
        $item = Item::factory()->create();
        $payload = [...$this->itemPayload($item, ''), 'costing_method' => 'standard'];

        $this->actingAs($this->manager)->put(route('inventory.items.update', $item), $payload)->assertSessionHasErrors('standard_cost');
        $this->actingAs($this->manager)->put(route('inventory.items.update', $item), [...$payload, 'standard_cost' => '4.25'])->assertSessionHasNoErrors();
        $this->assertSame('standard', $item->refresh()->costing_method->value);

        $this->actingAs($this->manager)->put(route('inventory.items.update', $item), [...$payload, 'costing_method' => 'fifo', 'standard_cost' => '4.25'])
            ->assertSessionHasErrors('costing_method');
    }

    /** @return array<string, mixed> */
    private function itemPayload(Item $item, string $standardCost): array
    {
        return [
            'sku' => $item->sku,
            'name' => $item->name,
            'type' => $item->type->value,
            'item_class' => $item->item_class->value,
            'base_uom_id' => $item->base_uom_id,
            'tracking' => $item->tracking->value,
            'removal_strategy' => $item->removal_strategy->value,
            'costing_method' => $item->costing_method->value,
            'standard_cost' => $standardCost,
            'status' => $item->status->value,
        ];
    }
}
