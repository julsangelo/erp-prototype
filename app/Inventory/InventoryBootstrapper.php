<?php

namespace App\Inventory;

use App\Accounting\ChartBootstrapper;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\ReasonAffects;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Location;
use App\Models\ReasonCode;
use App\Models\Uom;
use App\Models\UomCategory;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the rows every company needs before stock can move. Safe to run any number of times.
 */
class InventoryBootstrapper
{
    /** @var array<string, string> */
    public const array VIRTUAL_LOCATIONS = [
        'supplier' => 'Supplier',
        'customer' => 'Customer',
        'production' => 'Production / WIP',
        'transit' => 'Transit',
        'scrap' => 'Scrap',
        'adjustment' => 'Inventory adjustment',
    ];

    /**
     * Virtual locations, system reason codes, base units, default accounts and the chart of accounts (seeded from
     * the business profile when the company has none) always; the main warehouse
     * (with Stock and Receiving locations) only when the company has no warehouse yet.
     */
    public function ensureForCompany(Company $company, string $warehouseCode = 'MAIN', string $warehouseName = 'Main warehouse'): void
    {
        $this->virtualLocations($company);
        $this->mainWarehouse($company, $warehouseCode, $warehouseName);
        $this->baseUnits($company);
        $this->reasonCodes($company);
        app(ChartBootstrapper::class)->ensureForCompany($company);
        $this->defaultAccounts($company);
    }

    private function virtualLocations(Company $company): void
    {
        foreach (self::VIRTUAL_LOCATIONS as $type => $name) {
            $type = LocationType::from($type);
            Location::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => (string) $type->systemCode()],
                ['name' => $name, 'type' => $type, 'is_system' => true, 'warehouse_id' => null],
            );
        }
    }

    private function mainWarehouse(Company $company, string $code, string $name): void
    {
        if (Warehouse::query()->where('company_id', $company->id)->exists()) {
            return;
        }

        $warehouse = Warehouse::query()->create(['company_id' => $company->id, 'code' => $code, 'name' => $name]);

        foreach (['STOCK' => 'Stock', 'RCV' => 'Receiving'] as $suffix => $locationName) {
            Location::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => "{$code}/{$suffix}"],
                ['warehouse_id' => $warehouse->id, 'name' => $locationName, 'type' => LocationType::Internal],
            );
        }
    }

    private function baseUnits(Company $company): void
    {
        $references = [
            'Unit' => ['Pieces', 'pcs', 0],
            'Weight' => ['Kilogram', 'kg', 3],
            'Volume' => ['Liter', 'L', 3],
            'Length' => ['Meter', 'm', 2],
        ];

        foreach ($references as $categoryName => [$name, $symbol, $precision]) {
            $category = UomCategory::query()->firstOrCreate(['company_id' => $company->id, 'name' => $categoryName]);

            if (! Uom::query()->where('category_id', $category->id)->exists()
                && ! Uom::query()->where('company_id', $company->id)->where('symbol', $symbol)->exists()) {
                Uom::query()->create([
                    'company_id' => $company->id,
                    'category_id' => $category->id,
                    'name' => $name,
                    'symbol' => $symbol,
                    'ratio' => '1',
                    'rounding_precision' => $precision,
                    'is_reference' => true,
                ]);
            }
        }
    }

    private function reasonCodes(Company $company): void
    {
        $codes = [
            ['CNT', 'Count variance', ReasonAffects::Adjustment, true, false, null],
            ['OPN', 'Opening balance', ReasonAffects::Adjustment, true, true, null],
            ['BIR', 'For BIR destruction', ReasonAffects::Scrap, false, true, ['Notice to BIR', 'Witness', 'Photos', 'Count sheet']],
            ['EXP', 'Expired', ReasonAffects::Scrap, false, false, null],
            ['DMG', 'Damaged', ReasonAffects::Scrap, false, false, null],
            ['QCR', 'QC reject', ReasonAffects::Scrap, false, false, null],
        ];

        foreach ($codes as [$code, $name, $affects, $system, $approval, $attachments]) {
            ReasonCode::query()->firstOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                [
                    'name' => $name,
                    'affects' => $affects,
                    'is_system' => $system,
                    'requires_approval' => $approval,
                    'required_attachments' => $attachments,
                ],
            );
        }
    }

    private function defaultAccounts(Company $company): void
    {
        if (! Schema::hasColumn('inventory_settings', 'default_accounts')) {
            return;
        }

        $settings = InventorySetting::current();
        if ($settings->company_id === $company->id && $settings->default_accounts === null) {
            $settings->default_accounts = AccountRole::defaults();
            $settings->save();
        }
    }
}
