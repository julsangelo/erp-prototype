<?php

namespace Database\Seeders;

use App\Accounting\AccountMapper;
use App\Accounting\Enums\MappingScope;
use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\ReplenishBy;
use App\Inventory\Enums\Tracking;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\PostingService;
use App\Manufacturing\BomService;
use App\Manufacturing\ProductionOrderService;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemUomConversion;
use App\Models\Location;
use App\Models\ReorderRule;
use App\Models\Uom;
use App\Models\UomCategory;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use Illuminate\Database\Seeder;

/**
 * Demo food manufacturer (local and testing only): Main warehouse VAL with zones, units, categories with
 * GL accounts, ~10 items, two posted receipts and a small manufacturing example (pandesal BOM, one
 * released production order).
 */
class InventoryDemoSeeder extends Seeder
{
    public function run(DocumentService $documents, PostingService $posting): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $company = Company::current();
        app(InventoryBootstrapper::class)->ensureForCompany($company, 'VAL', 'Main warehouse – Valenzuela');

        if (Item::query()->where('company_id', $company->id)->where('sku', 'RM-FLOUR')->exists()) {
            return;
        }

        $warehouse = Warehouse::query()->where('company_id', $company->id)->orderBy('id')->firstOrFail();
        $locations = $this->locations($company, $warehouse);
        $units = $this->units($company);
        $categories = $this->categories($company);
        $items = $this->items($company, $units, $categories);

        foreach (['RM-FLOUR' => ['200', '500', '50'], 'RM-SUGAR' => ['100', '300', '25'], 'PK-BTL' => ['2400', '9600', '240']] as $sku => [$min, $max, $multiple]) {
            ReorderRule::query()->create([
                'company_id' => $company->id,
                'item_id' => $items[$sku]->id,
                'warehouse_id' => $warehouse->id,
                'min_qty' => $min,
                'max_qty' => $max,
                'multiple' => $multiple,
            ]);
        }

        $user = User::query()->where('email', 'system.admin@example.com')->first();

        if ($user === null) {
            return;
        }

        $date = now()->subDays(3)->toDateString();
        $receipts = [
            ['Golden Grains Milling', 'PO-1001', [
                ['RM-FLOUR', '400', 'kg', 'RM', 'LOT-FL-2611', '+120 days', '42.50'],
                ['RM-SUGAR', '150', 'kg', 'RM', 'LOT-SG-2611', '+300 days', '68.00'],
                ['RM-OIL', '2', 'drum', 'RM', 'LOT-OIL-2611', '+180 days', '19000.00'],
                ['RM-SALT', '25', 'kg', 'RM', null, null, '18.00'],
                ['RM-YEAST', '5000', 'g', 'RM', 'LOT-YS-2611', '+90 days', '0.45'],
            ]],
            ['Metro Packaging Corp.', 'PO-1002', [
                ['PK-BTL', '50', 'case', 'PK', null, null, '76.80'],
                ['PK-BOX', '500', 'pcs', 'PK', null, null, '12.00'],
                ['PK-FILM', '80', 'kg', 'PK', null, null, '150.00'],
            ]],
        ];

        foreach ($receipts as $index => [$partner, $reference, $lines]) {
            $document = $documents->createDraft($user, DocumentType::Receipt, [
                'posting_date' => $date,
                'reference' => $reference,
                'partner_name' => $partner,
                'to_location_id' => $locations['RCV']->id,
                'lines' => array_values(array_map(fn (array $line): array => [
                    'item_id' => $items[$line[0]]->id,
                    'qty' => $line[1],
                    'uom_id' => $units[$line[2]]->id,
                    'to_location_id' => $locations[$line[3]]->id,
                    'lot_no' => $line[4],
                    'expiry_date' => $line[5] === null ? null : now()->modify($line[5])->toDateString(),
                    'unit_cost' => $line[6],
                ], $lines)),
            ]);
            $posting->post($document, $user, "demo-seed-receipt-{$index}");
        }

        $this->manufacturing($company, $warehouse, $locations, $items, $user);
    }

    /**
     * Pandesal line: work center, active BOM (100 pcs per batch), a released order for 500 pcs that reserves
     * its raw materials, and a Make reorder rule so replenishment shows a production suggestion.
     *
     * @param  array<string, Location>  $locations
     * @param  array<string, Item>  $items
     */
    private function manufacturing(Company $company, Warehouse $warehouse, array $locations, array $items, User $user): void
    {
        if (! InventorySetting::current()->enabled(Feature::Manufacturing)) {
            return;
        }

        $center = WorkCenter::query()->create([
            'company_id' => $company->id,
            'code' => 'MIX-1',
            'name' => 'Mixing and baking line 1',
            'cost_per_hour' => '350',
            'overhead_per_hour' => '150',
            'capacity_hours_per_day' => '16',
            'efficiency_pct' => '90',
        ]);
        $boms = app(BomService::class);
        $line = fn (string $sku, string $qty, string $consumption = 'manual'): array => [
            'component_item_id' => $items[$sku]->id,
            'qty' => $qty,
            'uom_id' => $items[$sku]->base_uom_id,
            'scrap_pct' => '0',
            'consumption' => $consumption,
            'is_phantom' => false,
        ];
        $bom = $boms->create($user, [
            'item_id' => $items['FG-PANDESAL']->id,
            'output_qty' => '100',
            'output_uom_id' => $items['FG-PANDESAL']->base_uom_id,
            'lines' => [
                $line('RM-FLOUR', '5'),
                $line('RM-SUGAR', '0.5'),
                $line('RM-YEAST', '0.05'),
                $line('RM-SALT', '0.1', 'backflush'),
            ],
            'operations' => [['work_center_id' => $center->id, 'hours_per_batch' => '2']],
        ]);
        $boms->activate($bom, $user);

        $orders = app(ProductionOrderService::class);
        $orders->release($orders->create($user, [
            'item_id' => $items['FG-PANDESAL']->id,
            'planned_qty' => '500',
            'planned_date' => now()->addDay()->toDateString(),
            'source_location_id' => $locations['RM']->id,
            'output_location_id' => $locations['FG']->id,
            'notes' => 'Demo order: morning batch.',
        ]), $user);

        ReorderRule::query()->create([
            'company_id' => $company->id,
            'item_id' => $items['FG-PANDESAL']->id,
            'warehouse_id' => $warehouse->id,
            'min_qty' => '1000',
            'max_qty' => '2000',
            'multiple' => '100',
            'replenish_by' => ReplenishBy::Production,
        ]);
    }

    /** @return array<string, Location> keyed by the last code segment */
    private function locations(Company $company, Warehouse $warehouse): array
    {
        $code = $warehouse->code;
        $zones = [
            'RM' => ['Raw materials', null, false, false],
            'PK' => ['Packaging', null, false, false],
            'FG' => ['Finished goods', null, false, false],
            'QC' => ['Quality control hold', null, false, true],
            'A-01' => ['Rack A-01', 'RM', true, false],
            'A-02' => ['Rack A-02', 'RM', true, false],
        ];
        $locations = [
            'STOCK' => Location::query()->where('company_id', $company->id)->where('code', "{$code}/STOCK")->firstOrFail(),
            'RCV' => Location::query()->where('company_id', $company->id)->where('code', "{$code}/RCV")->firstOrFail(),
        ];

        foreach ($zones as $suffix => [$name, $parent, $isBin, $quarantine]) {
            $parentLocation = $parent === null ? null : ($locations[$parent] ?? null);
            $locations[$suffix] = Location::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => ($parentLocation->code ?? $code)."/{$suffix}"],
                [
                    'warehouse_id' => $warehouse->id,
                    'parent_id' => $parentLocation?->id,
                    'name' => $name,
                    'type' => LocationType::Internal,
                    'is_bin' => $isBin,
                    'is_quarantine' => $quarantine,
                ],
            );
        }

        return $locations;
    }

    /** @return array<string, Uom> keyed by symbol */
    private function units(Company $company): array
    {
        $categories = UomCategory::query()->where('company_id', $company->id)->pluck('id', 'name');
        $extra = [
            'g' => ['Gram', 'Weight', '0.001', 0],
            'case' => ['Case', 'Unit', '1', 0],
            'bottle' => ['Bottle', 'Unit', '1', 0],
            'drum' => ['Drum (200 L)', 'Volume', '200', 0],
            'pail' => ['Pail (20 L)', 'Volume', '20', 0],
        ];

        foreach ($extra as $symbol => [$name, $category, $ratio, $precision]) {
            Uom::query()->firstOrCreate(
                ['company_id' => $company->id, 'symbol' => $symbol],
                ['category_id' => $categories[$category], 'name' => $name, 'ratio' => $ratio, 'rounding_precision' => $precision],
            );
        }

        $units = [];

        foreach (Uom::query()->where('company_id', $company->id)->get() as $uom) {
            $units[$uom->symbol] = $uom;
        }

        return $units;
    }

    /** @return array<string, ItemCategory> keyed by code */
    private function categories(Company $company): array
    {
        $rows = [
            'RM' => ['Raw materials', null, RemovalStrategy::Fefo, ['inventory_account' => '1150', 'cogs_account' => '5100', 'grni_account' => '2110', 'adjustment_account' => '5190', 'loss_account' => '5191', 'wip_account' => '1160']],
            'RM-ING' => ['Dry ingredients', 'RM', RemovalStrategy::Fefo, []],
            'PKG' => ['Packaging materials', null, RemovalStrategy::Fifo, ['inventory_account' => '1150']],
            'FG' => ['Finished goods', null, RemovalStrategy::Fefo, ['inventory_account' => '1140', 'cogs_account' => '5100']],
        ];
        $categories = [];

        foreach ($rows as $code => [$name, $parent, $strategy, $accounts]) {
            $categories[$code] = ItemCategory::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                [
                    'name' => $name,
                    'parent_id' => $parent === null ? null : ($categories[$parent] ?? null)?->id,
                    'removal_strategy' => $strategy,
                    'default_costing_method' => 'moving_average',
                ],
            );
            foreach ($accounts as $column => $accountCode) {
                $role = str_replace('_account', '', $column);
                $role = match ($role) {
                    'inventory' => 'inventory', 'cogs' => 'cogs', 'grni' => 'grni', 'adjustment' => 'adjustment', 'loss' => 'loss', 'wip' => 'wip', default => null
                };
                if ($role === null) {
                    continue;
                }
                $account = GlAccount::query()->where('company_id', $company->id)->where('code', $accountCode)->first();
                app(AccountMapper::class)->set($company->id, $role, MappingScope::ItemCategory, $categories[$code]->id, $account, check: false);
            }
        }

        return $categories;
    }

    /**
     * @param  array<string, Uom>  $units
     * @param  array<string, ItemCategory>  $categories
     * @return array<string, Item>
     */
    private function items(Company $company, array $units, array $categories): array
    {
        $rows = [
            ['RM-FLOUR', 'Wheat flour, first class', ItemClass::RawMaterial, 'RM-ING', 'kg', Tracking::Lot, true, []],
            ['RM-SUGAR', 'Refined sugar', ItemClass::RawMaterial, 'RM-ING', 'kg', Tracking::Lot, true, []],
            ['RM-SALT', 'Iodized salt', ItemClass::RawMaterial, 'RM-ING', 'kg', Tracking::None, false, []],
            ['RM-YEAST', 'Instant dry yeast', ItemClass::RawMaterial, 'RM-ING', 'kg', Tracking::Lot, true, []],
            ['RM-OIL', 'Refined palm oil', ItemClass::RawMaterial, 'RM', 'L', Tracking::Lot, true, ['pail' => '20']],
            ['PK-BTL', 'PET bottle 320 ml', ItemClass::Packaging, 'PKG', 'pcs', Tracking::None, false, ['case' => '24']],
            ['PK-BOX', 'Corrugated carton box', ItemClass::Packaging, 'PKG', 'pcs', Tracking::None, false, []],
            ['PK-FILM', 'Shrink film roll', ItemClass::Packaging, 'PKG', 'kg', Tracking::None, false, []],
            ['FG-PANDESAL', 'Pandesal, 10-pc pack', ItemClass::FinishedGood, 'FG', 'pcs', Tracking::Lot, true, ['case' => '24']],
            ['FG-COOKIE', 'Butter cookies 200 g', ItemClass::FinishedGood, 'FG', 'pcs', Tracking::Lot, true, ['case' => '12']],
            ['FG-KETCHUP', 'Banana ketchup 320 g', ItemClass::FinishedGood, 'FG', 'bottle', Tracking::Lot, true, ['case' => '24']],
        ];
        $items = [];

        foreach ($rows as [$sku, $name, $class, $category, $unit, $tracking, $expiry, $conversions]) {
            $finished = $class === ItemClass::FinishedGood;
            $item = Item::query()->create([
                'company_id' => $company->id,
                'sku' => $sku,
                'name' => $name,
                'item_class' => $class,
                'category_id' => $categories[$category]->id,
                'base_uom_id' => $units[$unit]->id,
                'purchase_uom_id' => $finished ? null : $units[$unit]->id,
                'sales_uom_id' => $finished ? $units['case']->id : null,
                'tracking' => $tracking,
                'has_expiry' => $expiry,
                'shelf_life_days' => $expiry ? ($finished ? 14 : 180) : null,
                'expiry_alert_days' => $expiry ? ($finished ? 3 : 30) : null,
                'removal_strategy' => $expiry ? RemovalStrategy::Fefo : RemovalStrategy::Fifo,
                'is_purchasable' => ! $finished,
                'is_sellable' => $finished,
                'is_manufactured' => $finished,
                'qc_required' => false,
            ]);

            foreach ($conversions as $symbol => $factor) {
                ItemUomConversion::query()->create([
                    'company_id' => $company->id,
                    'item_id' => $item->id,
                    'uom_id' => $units[$symbol]->id,
                    'factor_to_base' => $factor,
                    'is_purchase' => ! $finished,
                    'is_sales' => $finished,
                ]);
            }

            $items[$sku] = $item;
        }

        return $items;
    }
}
