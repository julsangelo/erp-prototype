<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\BomStatus;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\Reservation;
use App\Models\StockDocument;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class InventoryDemoSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_demo_seeder_builds_a_food_manufacturer(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('warehouses', ['code' => 'VAL']);
        $this->assertDatabaseHas('locations', ['code' => 'VAL/QC', 'is_quarantine' => true]);
        $this->assertDatabaseHas('locations', ['code' => 'VAL/RM/A-01', 'is_bin' => true]);
        $this->assertDatabaseHas('locations', ['code' => 'V/ADJ', 'is_system' => true]);
        $this->assertDatabaseHas('reason_codes', ['code' => 'BIR', 'requires_approval' => true]);
        $this->assertGreaterThanOrEqual(10, Item::query()->where('sku', 'like', 'RM-%')->orWhere('sku', 'like', 'PK-%')->orWhere('sku', 'like', 'FG-%')->count());
        $this->assertSame(2, StockDocument::query()->where('doc_type', DocumentType::Receipt)->where('status', 'posted')->count());

        $this->seed(DatabaseSeeder::class);
        $this->assertSame(2, StockDocument::query()->where('doc_type', DocumentType::Receipt)->count());
    }

    public function test_the_demo_seeder_adds_a_small_manufacturing_example(): void
    {
        $this->seed(DatabaseSeeder::class);

        $fg = Item::query()->where('sku', 'FG-PANDESAL')->firstOrFail();
        $this->assertSame(BomStatus::Active, BomService::activeFor($fg->id)?->status);
        $order = ProductionOrder::query()->where('item_id', $fg->id)->sole();
        $this->assertSame(ProductionOrderStatus::Released, $order->status);
        $this->assertSame(4, $order->materials()->count());
        $this->assertTrue(Reservation::query()->where('source_id', $order->id)->exists());
        $this->assertDatabaseHas('reorder_rules', ['item_id' => $fg->id, 'replenish_by' => 'production']);

        $this->seed(DatabaseSeeder::class);
        $this->assertSame(1, ProductionOrder::query()->count());
    }

    public function test_the_demo_admin_lands_on_the_inventory_overview(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->actingAs(User::query()->where('email', 'system.admin@example.com')->firstOrFail())
            ->get(route('home'))
            ->assertRedirectToRoute('inventory.overview');
    }
}
