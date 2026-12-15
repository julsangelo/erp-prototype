<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\RecordStatus;
use App\Models\ActivityLog;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemUomConversion;
use App\Models\ReasonCode;
use App\Models\Uom;
use App\Models\UomCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Settings › Units of measure, Item categories and Reason codes.
 */
class MasterDataSetupTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installLegacyAccountColumns();
        $this->withoutVite();
        $this->setUpInventory();
        $this->admin = User::factory()->admin()->create();
    }

    private function unit(string $symbol): Uom
    {
        return Uom::query()->where('symbol', $symbol)->firstOrFail();
    }

    // Units of measure

    public function test_the_units_page_lists_units_conversions_and_items(): void
    {
        $item = Item::factory()->create(['sku' => 'FG-1001']);
        ItemUomConversion::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'uom_id' => $this->unit('kg')->id, 'factor_to_base' => '24', 'is_sales' => true]);

        $this->actingAs($this->admin)->get(route('inventory.uoms.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/setup/uoms')
                ->has('categories', 4)
                ->has('units', 4)
                ->has('units.0', fn (AssertableInertia $row) => $row
                    ->hasAll(['id', 'category_id', 'category', 'name', 'symbol', 'ratio', 'rounding_precision', 'is_reference', 'barcode', 'status', 'in_use']))
                ->has('conversions', 1)
                ->where('conversions.0.factor', '24')
                ->where('conversions.0.base_symbol', 'pcs')
                ->where('conversions.0.is_sales', true)
                ->has('items', 1));
    }

    public function test_units_are_created_and_validated(): void
    {
        $weight = UomCategory::query()->where('name', 'Weight')->firstOrFail();
        $this->actingAs($this->admin);

        $this->post(route('inventory.uoms.store'), ['category_id' => $weight->id, 'name' => 'Gram', 'symbol' => 'g', 'ratio' => '0.001', 'rounding_precision' => 0])
            ->assertRedirect(route('inventory.uoms.index'))
            ->assertSessionHasNoErrors();
        $gram = $this->unit('g');
        $this->assertFalse($gram->is_reference);
        $this->assertSame('0.00100000', $gram->ratio);
        $this->assertSame('g', ActivityLog::query()->where('event', 'uom.created')->firstOrFail()->properties['after']['symbol'] ?? null);

        $this->post(route('inventory.uoms.store'), ['category_id' => $weight->id, 'name' => 'Gram again', 'symbol' => 'g', 'ratio' => '0.001', 'rounding_precision' => 0])->assertSessionHasErrors('symbol');
        $this->post(route('inventory.uoms.store'), ['category_id' => $weight->id, 'name' => 'Zero', 'symbol' => 'z', 'ratio' => '0', 'rounding_precision' => 0])->assertSessionHasErrors('ratio');
        $this->post(route('inventory.uoms.store'), ['category_id' => $weight->id, 'name' => 'Fine', 'symbol' => 'f', 'ratio' => '1', 'rounding_precision' => 5])->assertSessionHasErrors('rounding_precision');

        // The first unit of a new category is its base and must have ratio 1.
        $time = UomCategory::query()->create(['company_id' => $weight->company_id, 'name' => 'Time']);
        $this->post(route('inventory.uoms.store'), ['category_id' => $time->id, 'name' => 'Minute', 'symbol' => 'min', 'ratio' => '60', 'rounding_precision' => 0])->assertSessionHasErrors('ratio');
        $this->post(route('inventory.uoms.store'), ['category_id' => $time->id, 'name' => 'Hour', 'symbol' => 'h', 'ratio' => '1', 'rounding_precision' => 2])->assertSessionHasNoErrors();
        $this->assertTrue($this->unit('h')->is_reference);
    }

    public function test_units_in_use_keep_their_ratio_and_the_base_unit_cannot_be_deactivated(): void
    {
        $unit = Uom::factory()->create(['category_id' => $this->unit('pcs')->category_id, 'symbol' => 'dz', 'name' => 'Dozen', 'ratio' => '12', 'rounding_precision' => 0]);
        $this->actingAs($this->admin);

        $this->put(route('inventory.uoms.update', $unit), ['name' => 'Dozen', 'symbol' => 'dz', 'ratio' => '10', 'rounding_precision' => 0, 'status' => 'active'])->assertSessionHasNoErrors();
        $log = ActivityLog::query()->where('event', 'uom.updated')->firstOrFail();
        $this->assertSame('12', $log->properties['before']['ratio'] ?? null);
        $this->assertSame('10', $log->properties['after']['ratio'] ?? null);

        Item::factory()->create(['purchase_uom_id' => $unit->id]);
        $this->put(route('inventory.uoms.update', $unit), ['name' => 'Dozen', 'symbol' => 'dz', 'ratio' => '12', 'rounding_precision' => 0, 'status' => 'active'])->assertSessionHasErrors('ratio');
        $this->put(route('inventory.uoms.update', $unit), ['name' => 'Dozen', 'symbol' => 'dz', 'ratio' => '10', 'rounding_precision' => 0, 'status' => 'archived'])->assertSessionHasErrors('status');
        $this->put(route('inventory.uoms.update', $this->unit('pcs')), ['name' => 'Pieces', 'symbol' => 'pcs', 'ratio' => '1', 'rounding_precision' => 0, 'status' => 'archived'])->assertSessionHasErrors('status');
        $this->assertSame('10.00000000', $unit->refresh()->ratio);
    }

    public function test_item_conversions_carry_flags_and_barcodes_and_lock_their_factor_once_used(): void
    {
        $item = Item::factory()->create();
        $case = Uom::factory()->create(['category_id' => $this->unit('pcs')->category_id, 'symbol' => 'case', 'name' => 'Case']);
        $this->actingAs($this->admin);

        $this->post(route('inventory.conversions.store'), ['item_id' => $item->id, 'uom_id' => $item->base_uom_id, 'factor_to_base' => '2'])->assertSessionHasErrors('uom_id');
        $this->post(route('inventory.conversions.store'), ['item_id' => $item->id, 'uom_id' => $case->id, 'factor_to_base' => '-1'])->assertSessionHasErrors('factor_to_base');
        $this->post(route('inventory.conversions.store'), ['item_id' => $item->id, 'uom_id' => $case->id, 'factor_to_base' => '24', 'is_purchase' => true, 'is_sales' => true, 'barcode' => '4800000100015'])
            ->assertSessionHasNoErrors();
        $this->post(route('inventory.conversions.store'), ['item_id' => $item->id, 'uom_id' => $case->id, 'factor_to_base' => '12'])->assertSessionHasErrors('uom_id');

        $conversion = ItemUomConversion::query()->where('item_id', $item->id)->firstOrFail();
        $this->assertTrue($conversion->is_purchase && $conversion->is_sales);
        $this->assertSame('4800000100015', $conversion->barcode);
        $this->assertTrue(ActivityLog::query()->where('event', 'uom_conversion.created')->exists());

        $other = Item::factory()->create();
        $this->post(route('inventory.conversions.store'), ['item_id' => $other->id, 'uom_id' => $case->id, 'factor_to_base' => '6', 'barcode' => '4800000100015'])->assertSessionHasErrors('barcode');

        $this->receive($item, '1', '10');
        $this->draft(DocumentType::Delivery, [['item_id' => $item->id, 'qty' => '0.5', 'uom_id' => $case->id, 'from_location_id' => $this->stock->id]]);

        $this->put(route('inventory.conversions.update', $conversion), ['factor_to_base' => '12', 'is_purchase' => true])->assertSessionHasErrors('factor_to_base');
        $this->put(route('inventory.conversions.update', $conversion), ['factor_to_base' => '24', 'is_purchase' => false, 'is_sales' => true, 'barcode' => '4800000100022'])->assertSessionHasNoErrors();
        $conversion->refresh();
        $this->assertFalse($conversion->is_purchase);
        $this->assertSame('4800000100022', $conversion->barcode);
        $log = ActivityLog::query()->where('event', 'uom_conversion.updated')->firstOrFail();
        $this->assertTrue($log->properties['before']['is_purchase'] ?? null);
        $this->assertFalse($log->properties['after']['is_purchase'] ?? null);
    }

    // Item categories

    public function test_the_category_tree_counts_items_and_shows_where_each_account_comes_from(): void
    {
        InventorySetting::current()->forceFill(['default_accounts' => null])->save();
        $parent = ItemCategory::factory()->create(['name' => 'Finished goods', 'inventory_account' => '1140', 'cogs_account' => '5100']);
        $child = ItemCategory::factory()->create(['name' => 'Ketchup', 'parent_id' => $parent->id, 'loss_account' => '5199']);
        Item::factory()->count(2)->create(['category_id' => $child->id]);
        Item::factory()->create(['category_id' => $parent->id]);

        $this->actingAs($this->admin)->get(route('inventory.categories.index', ['category' => $child->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/setup/categories')
                ->has('categories', 2)
                ->where('categories.0.name', 'Finished goods')
                ->where('categories.0.item_count', 3)
                ->where('categories.1.depth', 1)
                ->where('categories.1.item_count', 2)
                ->where('selected.id', $child->id)
                ->where('selected.parent_name', 'Finished goods')
                ->where('accounts.0.code', '1140')
                ->where('accounts.0.source', 'parent')
                ->where('accounts.0.source_label', 'From Finished goods')
                ->where('accounts.3.source', 'company')
                ->where('accounts.3.code', '5190')
                ->where('accounts.4.source', 'category')
                ->where('accounts.4.source_label', 'Set here')
                ->has('companyAccounts', 6)
                ->has('options.costingMethods')
                ->has('options.trackings', 3));
    }

    public function test_categories_are_created_updated_and_validated(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('inventory.categories.store'), ['name' => 'Raw materials', 'code' => 'rm', 'removal_strategy' => 'fefo', 'default_tracking' => 'lot', 'shelf_life_days' => 365, 'inventory_account' => '1150'])
            ->assertSessionHasNoErrors();
        $parent = ItemCategory::query()->where('code', 'RM')->firstOrFail();
        $this->post(route('inventory.categories.store'), ['name' => 'Spices', 'code' => 'RM-SP', 'parent_id' => $parent->id])->assertSessionHasNoErrors();
        $child = ItemCategory::query()->where('code', 'RM-SP')->firstOrFail();

        $this->post(route('inventory.categories.store'), ['name' => 'Dup', 'code' => 'RM'])->assertSessionHasErrors('code');
        $this->post(route('inventory.categories.store'), ['name' => 'Bad', 'code' => 'X', 'default_costing_method' => 'lifo'])->assertSessionHasErrors('default_costing_method');
        $this->put(route('inventory.categories.update', $parent), ['name' => 'Raw materials', 'code' => 'RM', 'parent_id' => $child->id, 'status' => 'active'])->assertSessionHasErrors('parent_id');

        $this->put(route('inventory.categories.update', $child), ['name' => 'Spices & herbs', 'code' => 'RM-SP', 'parent_id' => $parent->id, 'loss_account' => '5191', 'status' => 'active'])->assertSessionHasNoErrors();
        $this->assertSame('5191', $child->refresh()->loss_account);
        $log = ActivityLog::query()->where('event', 'item_category.updated')->firstOrFail();
        $this->assertSame('Spices', $log->properties['before']['name'] ?? null);
        $this->assertSame('Spices & herbs', $log->properties['after']['name'] ?? null);

        Item::factory()->create(['category_id' => $child->id]);
        $this->put(route('inventory.categories.update', $child), ['name' => 'Spices & herbs', 'code' => 'RM-SP', 'parent_id' => $parent->id, 'status' => 'archived'])->assertSessionHasErrors('status');
        $this->assertSame(RecordStatus::Active, $child->refresh()->status);
    }

    // Reason codes

    public function test_the_reason_code_page_lists_codes_with_system_and_usage_flags(): void
    {
        $this->actingAs($this->admin)->get(route('inventory.reason-codes.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/setup/reason-codes')
                ->has('reasonCodes', 6)
                ->where('reasonCodes.0.code', 'BIR')
                ->where('reasonCodes.0.required_attachments', ['Notice to BIR', 'Witness', 'Photos', 'Count sheet'])
                ->where('reasonCodes.1.code', 'CNT')
                ->where('reasonCodes.1.is_system', true)
                ->where('reasonCodes.1.in_use', false)
                ->has('affectsOptions', 3));
    }

    public function test_reason_codes_are_created_with_attachments_and_validated(): void
    {
        $this->actingAs($this->admin);

        $this->post(route('inventory.reason-codes.store'), ['code' => 'smp', 'name' => 'Samples', 'affects' => 'adjustment', 'gl_account' => '6120', 'requires_approval' => true, 'required_attachments' => ['Photo', ' ', 'Photo', 'Request form']])
            ->assertSessionHasNoErrors();
        $reason = ReasonCode::query()->where('code', 'SMP')->firstOrFail();
        $this->assertSame(['Photo', 'Request form'], $reason->required_attachments);
        $this->assertFalse($reason->is_system);
        $this->assertTrue(ActivityLog::query()->where('event', 'reason_code.created')->where('subject_id', $reason->id)->exists());

        $this->post(route('inventory.reason-codes.store'), ['code' => 'SMP', 'name' => 'Dup', 'affects' => 'scrap'])->assertSessionHasErrors('code');
        $this->post(route('inventory.reason-codes.store'), ['code' => 'X Y', 'name' => 'Space', 'affects' => 'scrap'])->assertSessionHasErrors('code');
        $this->post(route('inventory.reason-codes.store'), ['code' => 'XY', 'name' => 'Bad affects', 'affects' => 'everything'])->assertSessionHasErrors('affects');
    }

    public function test_system_reason_codes_are_not_editable(): void
    {
        $count = ReasonCode::query()->where('code', 'CNT')->firstOrFail();
        $this->actingAs($this->admin);

        $this->put(route('inventory.reason-codes.update', $count), ['code' => 'CNT', 'name' => 'Renamed', 'affects' => 'adjustment', 'status' => 'archived'])
            ->assertSessionHasErrors('reason_code');

        $count->refresh();
        $this->assertSame('Count variance', $count->name);
        $this->assertSame(RecordStatus::Active, $count->status);
        $this->assertFalse(ActivityLog::query()->where('event', 'reason_code.updated')->exists());
    }

    public function test_reason_codes_in_use_can_only_be_deactivated_never_deleted(): void
    {
        $this->assertFalse(Route::has('inventory.reason-codes.destroy'));
        $expired = ReasonCode::query()->where('code', 'EXP')->firstOrFail();
        $item = Item::factory()->create();
        $this->receive($item, '5', '10');
        $this->draft(DocumentType::Scrap, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'from_location_id' => $this->stock->id]], ['reason_code_id' => $expired->id]);
        $this->actingAs($this->admin);

        $this->put(route('inventory.reason-codes.update', $expired), ['code' => 'EXP', 'name' => 'Expired stock', 'affects' => 'scrap', 'status' => 'active'])->assertSessionHasErrors('reason_code');
        $this->assertSame('Expired', $expired->refresh()->name);

        $this->put(route('inventory.reason-codes.update', $expired), ['code' => 'EXP', 'name' => 'Expired', 'affects' => 'scrap', 'status' => 'archived'])->assertSessionHasNoErrors();
        $this->assertSame(RecordStatus::Archived, $expired->refresh()->status);
        $this->assertDatabaseHas('reason_codes', ['id' => $expired->id]);
        $log = ActivityLog::query()->where('event', 'reason_code.updated')->firstOrFail();
        $this->assertSame('active', $log->properties['before']['status'] ?? null);
        $this->assertSame('archived', $log->properties['after']['status'] ?? null);

        $this->get(route('inventory.reason-codes.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reasonCodes.3.code', 'EXP')
            ->where('reasonCodes.3.in_use', true)
            ->where('reasonCodes.3.status', 'archived'));
    }

    public function test_the_features_page_shows_the_setup_sub_navigation_props(): void
    {
        $this->actingAs($this->admin)->get(route('inventory.settings.edit'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('inventory/settings'));
        $this->actingAs($this->manager)->get(route('inventory.uoms.index'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('inventory.categories.index'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('inventory.reason-codes.index'))->assertForbidden();
    }
}
