<?php

namespace Tests\Feature\Inventory;

use App\Models\Item;
use App\Models\ReorderRule;
use App\Models\User;
use Database\Factories\ItemFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Prop contracts of the Phase 1 pages.
 */
class InventoryPagesTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> name => [method, route, model] */
    public static function phaseOneRoutes(): array
    {
        return [
            'overview' => ['get', 'inventory.overview', ''],
            'items index' => ['get', 'inventory.items.index', ''],
            'items create' => ['get', 'inventory.items.create', ''],
            'items store' => ['post', 'inventory.items.store', ''],
            'items show' => ['get', 'inventory.items.show', 'item'],
            'items update' => ['put', 'inventory.items.update', 'item'],
            'items archive' => ['post', 'inventory.items.archive', 'item'],
            'stock index' => ['get', 'inventory.stock.index', ''],
            'movements index' => ['get', 'inventory.movements.index', ''],
            'documents index' => ['get', 'inventory.documents.index', ''],
            'documents create' => ['get', 'inventory.documents.create', ''],
            'documents store' => ['post', 'inventory.documents.store', ''],
            'documents show' => ['get', 'inventory.documents.show', 'document'],
            'documents update' => ['put', 'inventory.documents.update', 'document'],
            'documents submit' => ['post', 'inventory.documents.submit', 'document'],
            'documents approve' => ['post', 'inventory.documents.approve', 'document'],
            'documents post' => ['post', 'inventory.documents.post', 'document'],
            'documents cancel' => ['post', 'inventory.documents.cancel', 'document'],
            'documents reverse' => ['post', 'inventory.documents.reverse', 'document'],
            'documents receive' => ['post', 'inventory.documents.receive', 'document'],
        ];
    }

    #[DataProvider('phaseOneRoutes')]
    public function test_guests_are_redirected_and_users_without_the_key_are_forbidden(string $method, string $name, string $model): void
    {
        $url = $this->url($name, $model);

        $this->{$method}($url)->assertRedirect(route('login'));
        $this->actingAs($this->userWith([]))->{$method}($url, ['idempotency_key' => 'k'])->assertForbidden();
    }

    public function test_viewers_cannot_change_items_or_documents(): void
    {
        $viewer = User::factory()->create();
        $item = Item::factory()->create();
        $document = $this->deliveryDraft($item, '1');

        $this->actingAs($viewer)->get(route('inventory.items.index'))->assertOk();
        $this->actingAs($viewer)->get(route('inventory.documents.show', $document))->assertOk();
        $this->actingAs($viewer)->get(route('inventory.items.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('inventory.items.store'), [])->assertForbidden();
        $this->actingAs($viewer)->get(route('inventory.documents.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('inventory.documents.post', $document), ['idempotency_key' => 'k'])->assertForbidden();
        $this->actingAs($viewer)->post(route('inventory.documents.reverse', $document), ['idempotency_key' => 'k'])->assertForbidden();
    }

    public function test_home_goes_to_the_inventory_overview(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('home'))->assertRedirectToRoute('inventory.overview');
        $this->actingAs(User::factory()->create())->get(route('home'))->assertRedirectToRoute('inventory.overview');
    }

    public function test_the_overview_page_props(): void
    {
        $item = Item::factory()->create(['sku' => 'LOW-1']);
        ReorderRule::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'warehouse_id' => $this->stock->warehouse_id, 'min_qty' => '10', 'max_qty' => '50', 'multiple' => '12']);
        $this->receive($item, '4', '25');

        $this->actingAs($this->manager)->get(route('inventory.overview'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/overview')
            ->where('kpis.inventory_value', '100.00')
            ->where('kpis.value_by_class', [['label' => 'Raw material', 'value' => '100.00']])
            ->where('kpis.below_reorder_count', 1)
            ->where('kpis.awaiting_approval_count', 0)
            ->where('belowReorder.0', ['id' => $item->id, 'sku' => 'LOW-1', 'name' => $item->name, 'on_hand' => '4', 'min_qty' => '10', 'suggested' => '48', 'uom' => 'pcs'])
            ->has('expiring', 0)
            ->where('recentMoves.0.route', 'Supplier → MAIN/STOCK')
            ->where('recentMoves.0.qty', '+4 pcs')
            ->where('recentMoves.0.by', $this->clerk->name));

        $this->actingAs($this->clerk)->get(route('inventory.overview'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('kpis.inventory_value', null)
            ->where('kpis.value_by_class', null)
            ->where('kpis.expiring_value', null));
    }

    public function test_the_items_pages(): void
    {
        $item = Item::factory()->create(['sku' => 'ABC-1', 'standard_cost' => '9.5']);
        $this->receive($item, '12', '10');

        $this->actingAs($this->clerk)->get(route('inventory.items.index', ['search' => 'ABC']))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/items/index')
            ->where('filters', ['search' => 'ABC', 'class' => '', 'per_page' => 10, 'page' => 1])
            ->where('classCounts.0', ['value' => '', 'label' => 'All', 'count' => 1])
            ->where('items.data.0.sku', 'ABC-1')
            ->where('items.data.0.on_hand', '12')
            ->where('items.data.0.available', '12')
            ->where('items.data.0.item_class_label', 'Raw material')
            ->has('pageSizes'));

        $this->actingAs($this->clerk)->get(route('inventory.items.show', $item))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/items/show')
            ->where('item.sku', 'ABC-1')
            ->where('item.standard_cost', null)
            ->where('item.locks', ['base_uom' => true, 'costing' => true, 'tracking' => true])
            ->where('totals', ['on_hand' => '12', 'reserved' => '0', 'available' => '12', 'uom' => 'pcs'])
            ->where('onHandByLocation', [['location' => 'MAIN/STOCK', 'qty' => '12']])
            ->where('valuation', null)
            ->where('stockCard.opening.balance', '0')
            ->where('stockCard.rows.0.in', '12')
            ->where('stockCard.rows.0.unit_cost', null)
            ->where('bom', null)
            ->has('options.uoms')
            ->has('options.itemClasses', 7));

        $this->actingAs($this->manager)->get(route('inventory.items.show', $item))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('item.standard_cost', '9.5')
            ->where('valuation', ['average_cost' => '10.0000', 'stock_value' => '120.00'])
            ->where('stockCard.rows.0.unit_cost', '10.0000'));

        $this->actingAs($this->manager)->get(route('inventory.items.create'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/items/show')
            ->where('item', null));
    }

    public function test_items_can_be_created_updated_and_archived(): void
    {
        $this->actingAs($this->manager)->post(route('inventory.items.store'), [
            'sku' => 'NEW-1', 'name' => 'New item', 'type' => 'stockable', 'item_class' => 'packaging',
            'base_uom_id' => $this->pcs(), 'tracking' => 'none', 'removal_strategy' => 'fifo', 'costing_method' => 'moving_average',
            'is_sellable' => true,
        ])->assertSessionHasNoErrors();

        $item = Item::query()->where('sku', 'NEW-1')->firstOrFail();
        $this->assertTrue($item->is_sellable);
        $this->assertDatabaseHas('activity_log', ['event' => 'item.created', 'subject_id' => $item->id]);

        $this->actingAs($this->manager)->post(route('inventory.items.store'), [
            'sku' => 'NEW-1', 'name' => 'Duplicate', 'type' => 'stockable', 'item_class' => 'packaging',
            'base_uom_id' => $this->pcs(), 'tracking' => 'none', 'removal_strategy' => 'fifo', 'costing_method' => 'fifo',
        ])->assertSessionHasErrors(['sku', 'costing_method']);

        $this->actingAs($this->manager)->post(route('inventory.items.archive', $item))->assertSessionHasNoErrors();
        $this->assertSame('archived', $item->fresh()?->status->value);
    }

    public function test_the_stock_on_hand_page(): void
    {
        $lotItem = Item::factory()->lotTracked()->create(['sku' => 'LOT-1']);
        $this->receive($lotItem, '5', '2', null, 'A');
        $this->receive($lotItem, '7', '2', null, 'B');

        $this->actingAs($this->manager)->get(route('inventory.stock.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/stock/index')
            ->where('filters.view', 'location')
            ->has('views', 3)
            ->has('warehouses', 1)
            ->where('rows.total', 1)
            ->where('rows.data.0.sku', 'LOT-1')
            ->where('rows.data.0.location', 'MAIN/STOCK')
            ->where('rows.data.0.on_hand', '12')
            ->where('rows.data.0.value', '24.00')
            ->where('totalValue', '24.00')
            ->where('showLotColumns', true));

        $this->actingAs($this->clerk)->get(route('inventory.stock.index', ['view' => 'lot']))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rows.total', 2)
            ->where('rows.data.0.lot', 'A')
            ->where('rows.data.0.status', 'available')
            ->where('rows.data.0.value', null)
            ->where('totalValue', null));
    }

    public function test_the_documents_list(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '3');
        $this->deliveryDraft($item, '2');

        $this->actingAs($this->manager)->get(route('inventory.documents.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/documents/index')
            ->where('statusCounts', ['all' => 2, 'draft' => 1, 'for_approval' => 0, 'posted' => 1, 'cancelled' => 0])
            ->has('types', 8) // incl. Drop-ship (listed; created by Purchasing only)
            ->has('warehouses', 1)
            ->where('documents.total', 2)
            ->where('documents.data.1.number', $receipt->number)
            ->where('documents.data.1.route', 'V/SUP → MAIN/STOCK')
            ->where('documents.data.1.value', '30.00')
            ->where('documents.data.1.line_count', 1)
            ->where('documents.data.1.status', 'posted'));

        $this->actingAs($this->clerk)->get(route('inventory.documents.index', ['status' => 'posted']))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('documents.total', 1)
            ->where('statusCounts.all', 2)
            ->where('documents.data.0.value', null));
    }

    public function test_the_document_screen(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '3');
        $delivery = $this->deliveryDraft($item, '12');
        DB::table('activity_log')->insert([
            'company_id' => $delivery->company_id,
            'event' => 'payroll.document.reviewed',
            'subject_type' => $delivery->getMorphClass(),
            'subject_id' => $delivery->id,
            'description' => 'Confidential review',
        ]);

        $this->actingAs($this->clerk)->get(route('inventory.documents.show', $delivery))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/documents/show')
            ->where('document.number', $delivery->number)
            ->where('document.status', 'draft')
            ->where('document.lines.0.qty', '12')
            ->where('document.lines.0.qty_base', '12')
            ->where('document.lines.0.unit_cost', null)
            ->where('document.total', null)
            ->where('journalPreview', null)
            ->where('can', ['update' => true, 'submit' => false, 'approve' => false, 'post' => true, 'cancel' => true, 'reverse' => false, 'receive' => false])
            ->where('checks', fn ($checks): bool => collect($checks)->contains(fn (array $check): bool => ! $check['ok'] && str_contains($check['message'], 'Only 10 pcs')))
            ->has('idempotencyKey')
            ->has('options.items', 1)
            ->has('options.locations')
            ->has('types', 5)
            ->has('activity', 1));

        $this->actingAs($this->manager)->get(route('inventory.documents.show', $delivery))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('journalPreview', ['debit' => '5100', 'credit' => '1150', 'amount' => '36.00']));

        $this->actingAs($this->clerk)->get(route('inventory.documents.create', ['type' => 'transfer']))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/documents/show')
            ->where('document', null)
            ->where('type', 'transfer'));
    }

    public function test_the_movements_ledger(): void
    {
        $item = Item::factory()->create(['sku' => 'MOV-1']);
        $this->receive($item, '10', '3');

        $this->actingAs($this->manager)->get(route('inventory.movements.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('inventory/movements/index')
            ->where('moves.data.0.sku', 'MOV-1')
            ->where('moves.data.0.from', 'Supplier')
            ->where('moves.data.0.to', 'MAIN/STOCK')
            ->where('moves.data.0.qty', '10 pcs')
            ->where('moves.data.0.unit_cost', '3.0000')
            ->where('moves.data.0.total_cost', '30.00'));

        $this->actingAs($this->clerk)->get(route('inventory.movements.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('moves.data.0.unit_cost', null)
            ->where('moves.data.0.total_cost', null));
    }

    private function pcs(): int
    {
        return ItemFactory::unitId('pcs');
    }

    private function url(string $name, string $model): string
    {
        return match ($model) {
            'item' => route($name, Item::factory()->create()),
            'document' => route($name, $this->deliveryDraft(Item::factory()->create(), '1')),
            default => route($name),
        };
    }
}
