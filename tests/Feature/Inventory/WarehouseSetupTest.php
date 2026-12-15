<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\RecordStatus;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Worksite;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Settings › Warehouses & locations.
 */
class WarehouseSetupTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpInventory();
        $this->admin = User::factory()->admin()->create();
    }

    public function test_the_page_lists_the_tree_and_the_read_only_virtual_locations(): void
    {
        $this->actingAs($this->admin)->get(route('inventory.warehouses.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/setup/warehouses')
                ->has('warehouses', 1)
                ->where('warehouses.0.code', 'MAIN')
                ->has('locations', 2)
                ->where('locations.0.depth', 1)
                ->has('locations.0', fn (AssertableInertia $row) => $row
                    ->hasAll(['id', 'warehouse_id', 'parent_id', 'code', 'segment', 'name', 'type', 'type_label', 'is_bin', 'is_quarantine', 'status', 'depth', 'has_children', 'locked', 'stock_lines', 'value']))
                ->has('virtualLocations', 6)
                ->where('virtualLocations.0.code', 'V/SUP')
                ->has('types', 2)
                ->where('canSeeCosts', true));
    }

    public function test_warehouses_and_nested_locations_get_full_path_codes_and_are_logged(): void
    {
        $this->actingAs($this->admin)->post(route('inventory.warehouses.store'), ['code' => 'val', 'name' => 'Valenzuela'])
            ->assertRedirect(route('inventory.warehouses.index'))
            ->assertSessionHasNoErrors();
        $warehouse = Warehouse::query()->where('code', 'VAL')->firstOrFail();

        $this->post(route('inventory.locations.store'), ['warehouse_id' => $warehouse->id, 'code' => 'RM', 'name' => 'Raw materials', 'type' => 'internal'])->assertSessionHasNoErrors();
        $zone = Location::query()->where('code', 'VAL/RM')->firstOrFail();
        $this->post(route('inventory.locations.store'), ['warehouse_id' => $warehouse->id, 'parent_id' => $zone->id, 'code' => 'a-01', 'name' => 'Bin A-01', 'type' => 'internal', 'is_bin' => true])->assertSessionHasNoErrors();
        $this->post(route('inventory.locations.store'), ['warehouse_id' => $warehouse->id, 'code' => 'QC', 'name' => 'QC quarantine', 'type' => 'internal', 'is_quarantine' => true])->assertSessionHasNoErrors();

        $bin = Location::query()->where('code', 'VAL/RM/A-01')->firstOrFail();
        $this->assertSame($zone->id, $bin->parent_id);
        $this->assertTrue($bin->is_bin);
        $this->assertTrue(Location::query()->where('code', 'VAL/QC')->firstOrFail()->is_quarantine);

        $log = ActivityLog::query()->where('event', 'location.created')->where('subject_id', $bin->id)->firstOrFail();
        $this->assertSame('VAL/RM/A-01', $log->properties['after']['code'] ?? null);
        $this->assertTrue(ActivityLog::query()->where('event', 'warehouse.created')->exists());

        $this->get(route('inventory.warehouses.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('locations.0.code', 'MAIN/RCV')
            ->where('locations.2.code', 'VAL/QC')
            ->where('locations.3.code', 'VAL/RM')
            ->where('locations.3.has_children', true)
            ->where('locations.4.code', 'VAL/RM/A-01')
            ->where('locations.4.depth', 2));
    }

    public function test_location_input_is_validated(): void
    {
        $warehouseId = $this->stock->warehouse_id;
        $bin = Location::query()->create(['company_id' => $this->stock->company_id, 'warehouse_id' => $warehouseId, 'code' => 'MAIN/BIN', 'name' => 'Bin', 'is_bin' => true]);
        $this->actingAs($this->admin);

        $this->post(route('inventory.locations.store'), ['warehouse_id' => $warehouseId, 'code' => 'STOCK', 'name' => 'Duplicate', 'type' => 'internal'])->assertSessionHasErrors('code');
        $this->post(route('inventory.locations.store'), ['warehouse_id' => $warehouseId, 'code' => 'A/B', 'name' => 'Slash', 'type' => 'internal'])->assertSessionHasErrors('code');
        $this->post(route('inventory.locations.store'), ['warehouse_id' => $warehouseId, 'code' => 'X', 'name' => 'Scrap', 'type' => 'scrap'])->assertSessionHasErrors('type');
        $this->post(route('inventory.locations.store'), ['warehouse_id' => $warehouseId, 'parent_id' => $bin->id, 'code' => 'X', 'name' => 'In a bin', 'type' => 'internal'])->assertSessionHasErrors('parent_id');
        $this->post(route('inventory.locations.store'), ['code' => 'X', 'name' => 'No warehouse', 'type' => 'internal'])->assertSessionHasErrors('warehouse_id');
        $this->post(route('inventory.warehouses.store'), ['code' => 'V', 'name' => 'Reserved'])->assertSessionHasErrors('code');
        $this->post(route('inventory.warehouses.store'), ['code' => 'MAIN', 'name' => 'Duplicate'])->assertSessionHasErrors('code');

        $child = Location::query()->create(['company_id' => $this->stock->company_id, 'warehouse_id' => $warehouseId, 'parent_id' => $this->stock->id, 'code' => 'MAIN/STOCK/A', 'name' => 'A']);
        $this->put(route('inventory.locations.update', $this->stock), ['code' => 'STOCK', 'name' => 'Stock', 'type' => 'internal', 'is_bin' => true])->assertSessionHasErrors('is_bin');
        $this->put(route('inventory.locations.update', $this->stock), ['code' => 'STOCK', 'name' => 'Stock', 'type' => 'internal', 'parent_id' => $child->id])->assertSessionHasErrors('parent_id');
    }

    public function test_renaming_rebuilds_child_codes_until_the_first_move(): void
    {
        $child = Location::query()->create(['company_id' => $this->stock->company_id, 'warehouse_id' => $this->stock->warehouse_id, 'parent_id' => $this->stock->id, 'code' => 'MAIN/STOCK/A-01', 'name' => 'A-01', 'is_bin' => true]);
        $this->actingAs($this->admin);

        $this->put(route('inventory.locations.update', $this->stock), ['code' => 'STK', 'name' => 'Stock', 'type' => 'internal'])->assertSessionHasNoErrors();

        $this->assertSame('MAIN/STK', $this->stock->refresh()->code);
        $this->assertSame('MAIN/STK/A-01', $child->refresh()->code);
        $log = ActivityLog::query()->where('event', 'location.updated')->latest('id')->firstOrFail();
        $this->assertSame('MAIN/STOCK', $log->properties['before']['code'] ?? null);
        $this->assertSame('MAIN/STK', $log->properties['after']['code'] ?? null);

        // First move into the child locks the whole branch.
        $this->receive(Item::factory()->create(), '5', '10', $child);

        $this->put(route('inventory.locations.update', $this->stock), ['code' => 'STOCK', 'name' => 'Stock renamed', 'type' => 'internal'])->assertSessionHasErrors('code');
        $this->put(route('inventory.locations.update', $child), ['parent_id' => $this->stock->id, 'code' => 'A-02', 'name' => 'A-01', 'type' => 'internal', 'is_bin' => true])->assertSessionHasErrors('code');
        $this->put(route('inventory.locations.update', $child), ['parent_id' => $this->stock->id, 'code' => 'A-01', 'name' => 'A-01', 'type' => 'transit', 'is_bin' => true])->assertSessionHasErrors('type');
        $this->put(route('inventory.warehouses.update', $this->stock->warehouse_id), ['code' => 'MN', 'name' => 'Main', 'status' => 'active'])->assertSessionHasErrors('code');
        $this->assertSame('MAIN/STK/A-01', $child->refresh()->code);

        // Name and flags stay editable.
        $this->put(route('inventory.locations.update', $child), ['parent_id' => $this->stock->id, 'code' => 'A-01', 'name' => 'Bin A-01', 'type' => 'internal', 'is_bin' => true, 'is_quarantine' => true])->assertSessionHasNoErrors();
        $this->assertTrue($child->refresh()->is_quarantine);
        $this->get(route('inventory.warehouses.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('warehouses.0.locked', true)
            ->where('locations.1.code', 'MAIN/STK')
            ->where('locations.1.locked', true));
    }

    public function test_warehouse_code_changes_cascade_to_its_locations(): void
    {
        $this->actingAs($this->admin)->put(route('inventory.warehouses.update', $this->stock->warehouse_id), ['code' => 'VAL', 'name' => 'Valenzuela', 'status' => 'active'])
            ->assertSessionHasNoErrors();

        $this->assertSame('VAL/STOCK', $this->stock->refresh()->code);
        $this->assertSame('VAL/RCV', $this->receiving->refresh()->code);
    }

    public function test_system_locations_are_read_only(): void
    {
        $supplier = Location::query()->where('code', 'V/SUP')->firstOrFail();
        $this->actingAs($this->admin);

        $this->put(route('inventory.locations.update', $supplier), ['code' => 'SUP2', 'name' => 'Vendors', 'type' => 'internal'])->assertSessionHasErrors('location');
        $this->post(route('inventory.locations.deactivate', $supplier))->assertSessionHasErrors('location');

        $supplier->refresh();
        $this->assertSame('V/SUP', $supplier->code);
        $this->assertSame(RecordStatus::Active, $supplier->status);
    }

    public function test_locations_are_deactivated_never_deleted(): void
    {
        $this->assertFalse(Route::has('inventory.locations.destroy'));
        $this->assertFalse(Route::has('inventory.warehouses.destroy'));
        $this->actingAs($this->admin);

        $this->receive(Item::factory()->create(), '5', '10');
        $this->post(route('inventory.locations.deactivate', $this->stock))->assertSessionHasErrors('location');
        $this->assertSame(RecordStatus::Active, $this->stock->refresh()->status);

        $this->post(route('inventory.locations.deactivate', $this->receiving))->assertSessionHasNoErrors();
        $this->assertSame(RecordStatus::Archived, $this->receiving->refresh()->status);
        $this->assertDatabaseHas('locations', ['id' => $this->receiving->id]);
        $log = ActivityLog::query()->where('event', 'location.deactivated')->firstOrFail();
        $this->assertSame('active', $log->properties['before']['status'] ?? null);
        $this->assertSame('archived', $log->properties['after']['status'] ?? null);

        $this->put(route('inventory.warehouses.update', $this->stock->warehouse_id), ['code' => 'MAIN', 'name' => 'Main', 'status' => 'archived'])->assertSessionHasErrors('status');
    }

    public function test_the_optional_worksite_link_preserves_inventory_and_rejects_foreign_sites(): void
    {
        $plant = Worksite::factory()->create();
        $office = Worksite::factory()->create();
        $foreign = Worksite::factory()->create(['company_id' => Company::create(['name' => 'Other company'])->id]);
        $warehouse = Warehouse::query()->findOrFail($this->stock->warehouse_id);
        $item = Item::factory()->create();

        $this->actingAs($this->admin);
        $this->assertNull($warehouse->worksite_id);
        $this->assertFalse($office->warehouses()->exists());
        $this->receive($item, '5', '10');

        $write = ['code' => $warehouse->code, 'name' => $warehouse->name, 'status' => 'active'];
        $this->put(route('inventory.warehouses.update', $warehouse), [...$write, 'worksite_id' => $foreign->id])->assertNotFound();
        $this->put(route('inventory.warehouses.update', $warehouse), [...$write, 'worksite_id' => $plant->id])->assertSessionHasNoErrors();
        $this->post(route('inventory.warehouses.store'), ['code' => 'AUX', 'name' => 'Auxiliary', 'worksite_id' => $plant->id])
            ->assertSessionHasNoErrors();
        $this->assertCount(2, $plant->warehouses);
        $this->assertTrue($warehouse->refresh()->worksite->is($plant));

        $this->actingAs(User::factory()->withRole('hr_officer')->create())
            ->patch(route('hr.worksites.deactivate', $plant))->assertRedirectToRoute('hr.worksites.index');
        $this->get(route('inventory.warehouses.index'))->assertForbidden();
        $this->assertSame(RecordStatus::Active, $warehouse->refresh()->status);
        $this->assertSame(RecordStatus::Active, $this->stock->refresh()->status);
        $this->assertSame($plant->id, $warehouse->worksite_id);

        $this->actingAs($this->admin);
        $this->receive($item, '2', '10');
        $this->assertSame('7.0000', $this->onHand($item));
        $this->put(route('inventory.warehouses.update', $warehouse), [...$write, 'worksite_id' => null])->assertSessionHasNoErrors();
        $this->assertNull($warehouse->refresh()->worksite_id);
    }

    public function test_users_without_the_settings_key_are_forbidden(): void
    {
        $this->actingAs($this->manager)->get(route('inventory.warehouses.index'))->assertForbidden();
        $this->actingAs($this->manager)->post(route('inventory.warehouses.store'), ['code' => 'X', 'name' => 'X'])->assertForbidden();
    }
}
