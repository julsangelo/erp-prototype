<?php

namespace Tests\Feature\Inventory;

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\PostingService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemValuation;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Str;

trait InventoryTestHelpers
{
    protected Location $stock;

    protected Location $receiving;

    protected User $clerk;

    protected User $manager;

    protected function setUpInventory(): void
    {
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->stock = Location::query()->where('code', 'MAIN/STOCK')->firstOrFail();
        $this->receiving = Location::query()->where('code', 'MAIN/RCV')->firstOrFail();
        $this->clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->manager = User::factory()->withRole('inventory_manager')->create();
    }

    /**
     * @param  list<Feature>  $on
     * @param  list<Feature>  $off
     */
    protected function features(array $on = [], array $off = []): void
    {
        $settings = InventorySetting::current();
        $map = $settings->featureMap();

        foreach ($on as $feature) {
            $map[$feature->value] = true;
        }

        foreach ($off as $feature) {
            $map[$feature->value] = false;
        }

        $settings->features = $map;
        $settings->save();
    }

    /** @param  list<string>  $keys */
    protected function roleWith(array $keys): Role
    {
        $role = Role::query()->create(['key' => 'custom_'.Str::random(8), 'name' => 'Custom '.Str::random(6), 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('key', $keys)->pluck('id')->all());

        return $role;
    }

    /** @param  list<string>  $keys */
    protected function userWith(array $keys): User
    {
        return User::factory()->create(['role_id' => $this->roleWith($keys)->id]);
    }

    protected function secondLocation(?Warehouse $warehouse = null, string $code = 'MAIN/B-01'): Location
    {
        return Location::query()->create([
            'company_id' => Company::current()->id,
            'warehouse_id' => $warehouse->id ?? $this->stock->warehouse_id,
            'code' => $code,
            'name' => 'Second',
            'type' => LocationType::Internal,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $header
     */
    protected function draft(DocumentType $type, array $lines, array $header = [], ?User $user = null): StockDocument
    {
        return app(DocumentService::class)->createDraft($user ?? $this->clerk, $type, [
            'posting_date' => now()->toDateString(),
            ...$header,
            'lines' => $lines,
        ]);
    }

    protected function postDocument(StockDocument $document, ?User $user = null, ?string $key = null): StockDocument
    {
        return app(PostingService::class)->post($document, $user ?? $this->clerk, $key ?? (string) Str::uuid());
    }

    /** Post a receipt of $qty base units at $cost into $location (default MAIN/STOCK). */
    protected function receive(Item $item, string $qty, string $cost, ?Location $location = null, ?string $lotNo = null, ?string $expiry = null): StockDocument
    {
        return $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id,
            'qty' => $qty,
            'uom_id' => $item->base_uom_id,
            'to_location_id' => ($location ?? $this->stock)->id,
            'lot_no' => $lotNo,
            'expiry_date' => $expiry,
            'unit_cost' => $cost,
        ]]));
    }

    protected function deliver(Item $item, string $qty, ?Location $location = null, ?int $lotId = null): StockDocument
    {
        return $this->postDocument($this->deliveryDraft($item, $qty, $location, $lotId));
    }

    protected function deliveryDraft(Item $item, string $qty, ?Location $location = null, ?int $lotId = null): StockDocument
    {
        return $this->draft(DocumentType::Delivery, [[
            'item_id' => $item->id,
            'qty' => $qty,
            'uom_id' => $item->base_uom_id,
            'from_location_id' => ($location ?? $this->stock)->id,
            'lot_id' => $lotId,
        ]], ['partner_name' => 'Customer A']);
    }

    protected function onHand(Item $item, ?Location $location = null, ?int $lotId = null): string
    {
        $balance = StockBalance::query()
            ->where('item_id', $item->id)
            ->where('location_id', ($location ?? $this->stock)->id)
            ->where('lot_key', $lotId ?? 0)
            ->first();

        return $balance === null ? '0.0000' : $balance->qty_on_hand;
    }

    protected function valuation(Item $item): ItemValuation
    {
        return ItemValuation::query()->where('item_id', $item->id)->firstOrFail();
    }
}
