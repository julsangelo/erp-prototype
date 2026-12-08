<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Models\Item;
use App\Models\StockDocument;
use App\Models\StockMove;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ReceiptCostFallbackTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
    }

    /** @return array<string, mixed> */
    private function receiptLine(Item $item, string $qty = '10'): array
    {
        return ['item_id' => $item->id, 'qty' => $qty, 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => null];
    }

    public function test_a_blank_cost_uses_the_standard_cost(): void
    {
        $item = Item::factory()->create(['standard_cost' => '7.5']);
        $this->receive($item, '4', '100');

        $this->postDocument($this->draft(DocumentType::Receipt, [$this->receiptLine($item, '10')]));

        $this->assertSame('7.500000', $this->lastMoveCost($item));
        $this->assertSame('14.0000', $this->onHand($item));
    }

    public function test_a_blank_cost_without_a_standard_cost_uses_the_moving_average(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '20');

        $this->postDocument($this->draft(DocumentType::Receipt, [$this->receiptLine($item, '5')]));

        $this->assertSame('20.000000', $this->lastMoveCost($item));
        $this->assertSame('20.000000', $this->valuation($item)->average_cost);
        $this->assertSame('300.0000', $this->valuation($item)->total_value);
    }

    public function test_a_blank_cost_with_no_history_posts_at_zero(): void
    {
        $item = Item::factory()->create();

        $this->postDocument($this->draft(DocumentType::Receipt, [$this->receiptLine($item, '3')]));

        $this->assertSame('3.0000', $this->onHand($item));
        $this->assertSame('0.0000', $this->valuation($item)->total_value);
    }

    public function test_an_entered_cost_still_wins(): void
    {
        $item = Item::factory()->create(['standard_cost' => '7.5']);

        $this->receive($item, '2', '11');

        $this->assertSame('11.000000', $this->lastMoveCost($item));
    }

    public function test_the_document_warns_about_missing_costs_and_clerks_never_receive_cost_values(): void
    {
        $item = Item::factory()->create(['standard_cost' => '7.5']);
        $this->receive($item, '1', '100');
        $draft = $this->draft(DocumentType::Receipt, [$this->receiptLine($item), $this->receiptLine($item, '2')]);

        $message = 'Unit cost missing on 2 line(s); current item cost will be used';

        $this->actingAs($this->clerk)->get(route('inventory.documents.show', $draft))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('checks', fn ($checks): bool => collect($checks)->contains(fn (array $check): bool => $check['ok'] && $check['message'] === $message))
            ->where('document.lines.0.unit_cost', null)
            ->where('document.lines.0.amount', null)
            ->where('document.total', null)
            ->where('journalPreview', null));

        $posted = $this->actingAs($this->clerk)->post(route('inventory.documents.post', $draft), ['idempotency_key' => 'k-1']);
        $posted->assertRedirect(route('inventory.documents.show', $draft));

        // Look at cost-like props by value, not at substrings of the whole page: random ids, hashes and Faker data
        // can contain "100" by chance.
        // Figures: the standard cost 7.5, the earlier receipt cost 100, and the fallback amounts 10 × 7.5, 2 × 7.5 and their total.
        $figures = ['7.5', '100', '75', '15', '90'];
        $props = $this->actingAs($this->clerk)->get(route('inventory.documents.show', $draft))->viewData('page')['props'];
        $this->assertSame([], $this->costValues($props, $figures));
        // Control: the same scan finds the amounts for a user with the costs key.
        $managerProps = $this->actingAs($this->manager)->get(route('inventory.documents.show', $draft))->viewData('page')['props'];
        $this->assertSame(['.document.lines.0.amount = 75.00', '.document.lines.1.amount = 15.00', '.document.total = 90.00', '.journalPreview.amount = 90.00'], $this->costValues($managerProps, $figures));
        $this->actingAs($this->clerk)->get(route('inventory.documents.show', $draft))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('document.status', 'posted')->where('document.total', null)->where('document.lines.0.amount', null)->where('checks', []));
    }

    public function test_a_clerk_can_save_and_post_a_receipt_through_the_form_without_costs(): void
    {
        $item = Item::factory()->create(['standard_cost' => '2']);

        $this->actingAs($this->clerk)->post(route('inventory.documents.store'), [
            'doc_type' => 'receipt',
            'posting_date' => now()->toDateString(),
            'partner_name' => 'Acme',
            'lines' => [['item_id' => $item->id, 'qty' => '6', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => null]],
        ])->assertSessionHasNoErrors();

        $document = StockDocument::query()->latest('id')->firstOrFail();
        $this->actingAs($this->clerk)->post(route('inventory.documents.post', $document), ['idempotency_key' => 'k-2'])->assertSessionHasNoErrors();

        $this->assertSame('12.0000', $this->valuation($item)->total_value);
    }

    public function test_the_item_page_hides_the_standard_cost_from_clerks(): void
    {
        $item = Item::factory()->create(['standard_cost' => '7.5']);

        $this->actingAs($this->clerk)->get(route('inventory.items.show', $item))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('item.standard_cost', null));
    }

    private function lastMoveCost(Item $item): string
    {
        return (string) StockMove::query()->where('item_id', $item->id)->latest('id')->firstOrFail()->unit_cost;
    }

    /**
     * Paths of cost-like props (cost, amount, total, price, value) whose value numerically equals one of $figures.
     *
     * @param  list<string>  $figures
     * @return list<string>
     */
    private function costValues(mixed $data, array $figures, string $path = ''): array
    {
        $found = [];

        foreach (is_array($data) ? $data : [] as $key => $value) {
            $here = $path.'.'.$key;

            if (is_array($value)) {
                array_push($found, ...$this->costValues($value, $figures, $here));

                continue;
            }

            if (! is_string($key) || preg_match('/cost|amount|total|price|value/i', $key) !== 1 || (! is_string($value) && ! is_int($value) && ! is_float($value))) {
                continue;
            }

            $number = str_replace([',', '₱', ' '], '', (string) $value);

            foreach ($figures as $figure) {
                if (is_numeric($number) && (float) $number === (float) $figure) {
                    $found[] = "{$here} = {$value}";
                }
            }
        }

        return $found;
    }
}
