<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Manufacturing\BomService;
use App\Manufacturing\ProductionOrderService;
use App\Models\Bom;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\WorkCenter;
use Database\Factories\ItemFactory;
use Tests\Feature\Inventory\InventoryTestHelpers;

trait ManufacturingTestHelpers
{
    use InventoryTestHelpers;

    protected User $planner;

    protected function setUpManufacturing(): void
    {
        $this->setUpInventory();
        $this->features(on: [Feature::Manufacturing]);
        $this->planner = User::factory()->withRole('production_planner')->create();
    }

    protected function item(string $sku, ItemClass $class = ItemClass::RawMaterial, string $uom = 'pcs'): Item
    {
        return Item::factory()->create(['sku' => $sku, 'name' => $sku.' name', 'item_class' => $class, 'base_uom_id' => ItemFactory::unitId($uom)]);
    }

    protected function workCenter(string $code = 'WC-1', string $cost = '100', string $overhead = '50', string $capacity = '8', string $efficiency = '100'): WorkCenter
    {
        return WorkCenter::query()->create([
            'company_id' => Company::current()->id,
            'code' => $code,
            'name' => $code.' line',
            'cost_per_hour' => $cost,
            'overhead_per_hour' => $overhead,
            'capacity_hours_per_day' => $capacity,
            'efficiency_pct' => $efficiency,
        ]);
    }

    /**
     * Draft BOM (activated unless $activate is false).
     *
     * @param  list<array{0: Item, 1: string, 2?: string, 3?: string, 4?: bool}>  $lines  [component, qty, scrap %, consumption, phantom]
     * @param  list<array{0: WorkCenter, 1: string}>  $operations
     */
    protected function bom(Item $item, string $outputQty, array $lines, array $operations = [], bool $activate = true): Bom
    {
        $service = app(BomService::class);
        $bom = $service->create($this->planner, $this->bomData($item, $outputQty, $lines, $operations));

        return $activate ? $service->activate($bom, $this->planner) : $bom;
    }

    /**
     * @param  list<array{0: Item, 1: string, 2?: string, 3?: string, 4?: bool}>  $lines
     * @param  list<array{0: WorkCenter, 1: string}>  $operations
     * @return array{item_id: int, output_qty: string, output_uom_id: int, lines: list<array{component_item_id: int, qty: string, uom_id: int, scrap_pct: string, consumption: string, is_phantom: bool}>, operations: list<array{work_center_id: int, hours_per_batch: string}>}
     */
    protected function bomData(Item $item, string $outputQty, array $lines, array $operations = []): array
    {
        return [
            'item_id' => $item->id,
            'output_qty' => $outputQty,
            'output_uom_id' => $item->base_uom_id,
            'lines' => array_map(fn (array $line): array => [
                'component_item_id' => $line[0]->id,
                'qty' => $line[1],
                'uom_id' => $line[0]->base_uom_id,
                'scrap_pct' => $line[2] ?? '0',
                'consumption' => $line[3] ?? 'manual',
                'is_phantom' => $line[4] ?? false,
            ], $lines),
            'operations' => array_map(fn (array $operation): array => ['work_center_id' => $operation[0]->id, 'hours_per_batch' => $operation[1]], $operations),
        ];
    }

    protected function order(Item $item, string $qty, ?string $date = null): ProductionOrder
    {
        return app(ProductionOrderService::class)->create($this->planner, [
            'item_id' => $item->id,
            'planned_qty' => $qty,
            'planned_date' => $date ?? now()->toDateString(),
            'source_location_id' => $this->stock->id,
            'output_location_id' => $this->stock->id,
        ]);
    }

    protected function orders(): ProductionOrderService
    {
        return app(ProductionOrderService::class);
    }

    /** @return list<array{string, string, string}> [debit, credit, amount] of the order's journals without a stock move */
    protected function orderJournals(ProductionOrder $order): array
    {
        return InventoryJournalEntry::query()->where('production_order_id', $order->id)->orderBy('id')->get()
            ->map(fn (InventoryJournalEntry $entry): array => [$entry->debit_account, $entry->credit_account, $entry->amount])->values()->all();
    }
}
