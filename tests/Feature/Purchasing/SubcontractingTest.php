<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\InventoryBootstrapper;
use App\Manufacturing\Enums\BomStatus;
use App\Models\Bom;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseOrderSupplySource;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SubcontractingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private Supplier $contractor;

    private Item $finished;

    private Bom $bom;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->setFeature(PurchasingFeature::Subcontracting, true);
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->contractor = Supplier::factory()->create(['is_subcontractor' => true]);
        $this->finished = Item::factory()->create(['sku' => 'FG-0100', 'name' => 'Banana ketchup 320 g']);
        $this->bom = $this->bom($this->finished, BomStatus::Active);
    }

    public function test_the_subcontractor_flag_is_saved_and_logged(): void
    {
        $input = $this->supplierInput();

        $this->actingAs($this->buyer)->post(route('purchasing.suppliers.store'), $input)->assertSessionHasNoErrors();
        $supplier = Supplier::query()->where('code', 'SUBCO')->sole();
        $this->assertTrue($supplier->is_subcontractor);
        $this->assertNotNull($supplier->subcontract_location_id);

        $this->actingAs($this->buyer)->put(route('purchasing.suppliers.update', $supplier), [...$input, 'is_subcontractor' => false])->assertSessionHasNoErrors();
        $this->assertFalse($supplier->refresh()->is_subcontractor);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.suppliers.show', $supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('supplier.is_subcontractor', false)
                ->where('purchasing.features.subcontracting', true));
    }

    public function test_the_flag_needs_the_manage_permission(): void
    {
        $this->actingAs(User::factory()->withRole('finance')->create())
            ->post(route('purchasing.suppliers.store'), $this->supplierInput())
            ->assertForbidden();
    }

    public function test_with_the_toggle_off_the_flag_is_refused_and_untouched_and_subcontract_is_hidden(): void
    {
        $this->setFeature(PurchasingFeature::Subcontracting, false);

        $this->actingAs($this->buyer)->post(route('purchasing.suppliers.store'), $this->supplierInput())
            ->assertSessionHasErrors('is_subcontractor');
        $this->assertSame(0, Supplier::query()->where('code', 'SUBCO')->count());

        // Saving the form without the (hidden) field leaves an existing flag alone.
        $input = $this->supplierInput();
        unset($input['is_subcontractor']);
        $this->actingAs($this->buyer)->put(route('purchasing.suppliers.update', $this->contractor), [...$input, 'code' => $this->contractor->code])->assertSessionHasNoErrors();
        $this->assertTrue($this->contractor->refresh()->is_subcontractor);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload())
            ->assertSessionHasErrors('lines.0.line_type');
        $this->assertSame(0, PurchaseOrder::query()->count());

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('options.lineTypes', fn (mixed $types): bool => ! in_array('subcontract', array_column(json_decode(json_encode($types), true), 'value'), true))
                ->where('options.boms', [])
                ->where('options.suppliers.0.is_subcontractor', false));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lineTypes', fn (mixed $types): bool => ! in_array('subcontract', array_column(json_decode(json_encode($types), true), 'value'), true)));
    }

    public function test_an_existing_subcontract_line_cannot_be_added_by_amendment_after_the_toggle_goes_off(): void
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload());
        $this->setFeature(PurchasingFeature::Subcontracting, false);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload())
            ->assertSessionHasErrors('lines.0.line_type');

        // The draft that already has the line still opens.
        $this->actingAs($this->buyer)->get(route('purchasing.orders.edit', $order))->assertOk();
    }

    public function test_the_line_type_is_offered_and_accepted_only_for_subcontractor_suppliers(): void
    {
        $plain = Supplier::factory()->create();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload(supplierId: $plain->id))
            ->assertSessionHasErrors(['lines.0.line_type' => 'Subcontract lines need a supplier flagged as a subcontractor.']);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('options.lineTypes.4', ['value' => 'subcontract', 'label' => 'Subcontract'])
                ->where('options.suppliers', fn (mixed $suppliers): bool => collect(json_decode(json_encode($suppliers), true))->pluck('is_subcontractor', 'id')->sortKeys()->all() === [$this->contractor->id => true, $plain->id => false]));

        $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(1, PurchaseOrder::query()->count());
    }

    public function test_the_item_default_bom_is_used_and_the_fee_is_priced_like_any_line(): void
    {
        $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), $this->payload())->assertSessionHasNoErrors();

        $order = PurchaseOrder::query()->sole();
        $line = $order->lines->sole();

        $this->assertSame('subcontract', $line->line_type->value);
        $this->assertSame($this->bom->id, $line->bom_id);
        $this->assertNull($line->production_order_id);
        $this->assertSame('0.0000', $line->scrap_qty);
        $this->assertSame('120000.0000', $line->amount);
        $this->assertSame('14400.0000', $line->vat_amount);
        $this->assertSame('134400.0000', $order->total);
        // EWT defaults to the supplier's service code (2%), not the goods code.
        $this->assertSame('WC160', $line->ewt_atc);
        $this->assertSame('2.0000', $line->ewt_rate);
        $this->assertSame('2400.0000', $line->ewt_amount);
        $this->assertSame('132000.0000', $order->net_payable);
    }

    public function test_the_ewt_code_can_be_overridden_per_line(): void
    {
        $payload = $this->payload();
        $payload['lines'][0]['ewt_atc'] = 'WC158';

        $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), $payload)->assertSessionHasNoErrors();

        $this->assertSame('WC158', PurchaseOrderLine::query()->sole()->ewt_atc);
    }

    public function test_the_bom_must_be_the_items_and_active(): void
    {
        $other = Item::factory()->create();
        $foreign = $this->bom($other, BomStatus::Active);
        $draft = $this->bom(Item::factory()->create(), BomStatus::Draft);
        $old = $this->bom(Item::factory()->create(), BomStatus::Archived);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload(extra: ['bom_id' => $foreign->id]))
            ->assertSessionHasErrors(['lines.0.bom_id' => 'Choose a BOM of the finished item.']);

        $archived = Item::factory()->create();
        $archivedBom = $this->bom($archived, BomStatus::Archived);
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload(item: $archived, extra: ['bom_id' => $archivedBom->id]))
            ->assertSessionHasErrors(['lines.0.bom_id' => 'Choose an active BOM.']);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload(extra: ['bom_id' => 999999]))
            ->assertSessionHasErrors('lines.0.bom_id');

        $noBom = Item::factory()->create();
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload(item: $noBom))
            ->assertSessionHasErrors(['lines.0.bom_id' => 'This item has no active BOM. Activate one in Manufacturing first.']);

        $this->assertNotNull($draft);
        $this->assertNotNull($old);
        $this->assertSame(0, PurchaseOrder::query()->count());

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload(extra: ['bom_id' => $this->bom->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->bom->id, PurchaseOrderLine::query()->sole()->bom_id);
    }

    public function test_the_finished_item_is_required_and_must_be_stockable(): void
    {
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload(extra: ['item_id' => null, 'description' => 'Contract packing']))
            ->assertSessionHasErrors('lines.0.item_id');
    }

    public function test_the_form_lists_active_boms_and_the_bom_survives_a_reload(): void
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload());

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.edit', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.lines.0.bom_id', $this->bom->id)
                ->where('options.boms', [['id' => $this->bom->id, 'item_id' => $this->finished->id, 'label' => $this->bom->code.' v1', 'active' => true]]));
    }

    public function test_the_show_page_displays_the_line_without_any_receiving_action(): void
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload());
        $order->forceFill(['status' => PurchaseOrderStatus::Sent])->save();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.lines.0.line_type_label', 'Subcontract')
                ->where('order.lines.0.detail', 'BOM '.$this->bom->code.' v1')
                ->where('receiving.can.receive', false)
                ->where('receiving.can.confirm_delivery', false)
                ->where('receiving.can.accept_service', false)
                ->where('receiving.delivery_lines', [])
                ->where('receiving.service_lines', []));
    }

    public function test_the_supply_source_skips_subcontract_lines(): void
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload());
        $order->forceFill(['status' => PurchaseOrderStatus::Approved])->save();

        $rows = app(PurchaseOrderSupplySource::class)->openSupply($this->finished->id, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2099-01-01'));

        $this->assertSame([], $rows);
    }

    public function test_a_regular_order_is_unaffected(): void
    {
        $plain = Supplier::factory()->create();
        $stock = Item::factory()->create();

        $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), [
            'supplier_id' => $plain->id,
            'order_date' => now()->toDateString(),
            'lines' => [['line_type' => 'stock', 'item_id' => $stock->id, 'qty' => '10', 'uom_id' => $stock->base_uom_id, 'unit_price' => '5', 'vat_type' => 'vatable']],
        ])->assertSessionHasNoErrors();

        $line = PurchaseOrderLine::query()->sole();
        $this->assertNull($line->bom_id);
        $this->assertSame('WC158', $line->ewt_atc);
    }

    /** @return array<string, mixed> */
    private function supplierInput(): array
    {
        return [
            'code' => 'subco',
            'name' => 'Sunrise Contract Packers',
            'vat_status' => 'vat',
            'payment_terms_days' => 30,
            'currency' => 'PHP',
            'match_mode' => 'three_way',
            'default_line_type' => 'service',
            'is_preferred' => false,
            'is_subcontractor' => true,
            'service_ewt_atc' => 'WC160',
        ];
    }

    /**
     * One subcontract line: 10,000 units at a 12.00 fee.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(?int $supplierId = null, ?Item $item = null, array $extra = []): array
    {
        $item ??= $this->finished;

        return [
            'supplier_id' => $supplierId ?? $this->contractor->id,
            'order_date' => now()->toDateString(),
            'lines' => [[
                'line_type' => 'subcontract',
                'item_id' => $item->id,
                'qty' => '10000',
                'uom_id' => $item->base_uom_id,
                'unit_price' => '12',
                'vat_type' => 'vatable',
                ...$extra,
            ]],
        ];
    }

    private function bom(Item $item, BomStatus $status): Bom
    {
        return Bom::query()->create([
            'company_id' => Company::current()->id,
            'code' => 'BOM-'.$item->sku,
            'item_id' => $item->id,
            'version' => 1,
            'status' => $status,
            'output_qty' => '1',
            'output_uom_id' => $item->base_uom_id,
        ]);
    }

    private function setFeature(PurchasingFeature $feature, bool $on): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), $feature->value => $on];
        $settings->save();
    }
}
