<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountMapper;
use App\Accounting\ChartResolver;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\MappingScope;
use App\Inventory\Enums\LocationType;
use App\Inventory\Valuation\ReceiptRevaluationService;
use App\Inventory\Valuation\StandardCostService;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\Location;
use App\Models\StockBalance;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

/** Per-warehouse inventory accounts: amounts that are not tied to one move are split by quantity on hand. */
class PerWarehouseSplitTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private Location $cebu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
        $companyId = Company::current()->id;
        $warehouse = Warehouse::factory()->create(['company_id' => $companyId]);
        $this->cebu = Location::query()->create(['company_id' => $companyId, 'warehouse_id' => $warehouse->id, 'code' => 'CEB/STOCK', 'name' => 'Cebu stock', 'type' => LocationType::Internal]);
        $account = GlAccount::query()->create(['company_id' => $companyId, 'code' => '1171', 'name' => 'Inventory – Cebu', 'type' => AccountType::Asset, 'normal_balance' => AccountType::Asset->normalBalance(), 'status' => AccountStatus::Active]);
        app(AccountMapper::class)->set($companyId, 'inventory', MappingScope::Warehouse, $warehouse->id, $account);
    }

    private function perWarehouse(bool $on): void
    {
        AccountingSetting::current()->forceFill(['per_warehouse_accounts' => $on])->save();
    }

    /** @return list<array{0: string, 1: string}> [code, amount] */
    private function split(Item $item, string $amount): array
    {
        $parts = app(ChartResolver::class)->inventorySplit($item, BigDecimal::of($amount), StockBalance::query()->where('item_id', $item->id)->orderBy('location_id')->get());

        return array_map(fn (array $part): array => [$part[0], (string) $part[1]], $parts);
    }

    /** @return list<array{0: string, 1: string, 2: string}> debit, credit, amount of the item's standard cost entries */
    private function standardCostEntries(Item $item): array
    {
        return InventoryJournalEntry::query()->where('source_type', $item->getMorphClass())->where('source_id', $item->id)->orderBy('id')->get()
            ->map(fn (InventoryJournalEntry $entry): array => [$entry->debit_account, $entry->credit_account, $entry->amount])->all();
    }

    public function test_a_standard_cost_change_is_split_over_the_warehouses_and_adds_up_exactly(): void
    {
        $this->perWarehouse(true);
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($item, '1', '10');
        $this->receive($item, '2', '10', $this->cebu);

        $difference = app(StandardCostService::class)->change($item, '10.0001', $this->manager);

        $this->assertSame('0.0003', (string) $difference->toScale(4));
        $this->assertSame([['1150', '5189', '0.0001'], ['1171', '5189', '0.0002']], $this->standardCostEntries($item));

        // The last account takes the rounding so the parts always sum to the amount.
        $this->assertSame([['1150', '0.0003'], ['1171', '0.0007']], $this->split($item, '0.0010'));
        $this->assertSame([['1150', '-0.0003'], ['1171', '-0.0007']], $this->split($item, '-0.0010'));
    }

    public function test_a_receipt_revaluation_is_split_over_the_warehouses_holding_the_stock(): void
    {
        $this->perWarehouse(true);
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '4', '5');
        $this->receive($item, '6', '5', $this->cebu);

        app(ReceiptRevaluationService::class)->post(
            [['stock_document_line_id' => (int) $receipt->lines()->value('id'), 'amount' => '20']],
            '2120', 'landed_cost', 9, CarbonImmutable::today(), $this->manager, 'split-lc-1',
        );

        $entries = InventoryJournalEntry::query()->where('source_type', 'landed_cost')->where('source_id', 9)->orderBy('id')->get()
            ->map(fn (InventoryJournalEntry $entry): array => [$entry->debit_account, $entry->credit_account, $entry->amount])->all();
        $this->assertSame([['1150', '2120', '8.0000'], ['1171', '2120', '12.0000']], $entries);
        $this->assertSame('20.0000', (string) BigDecimal::of($entries[0][2])->plus($entries[1][2]));
    }

    public function test_stock_at_zero_or_below_falls_back_to_the_default_account(): void
    {
        $this->perWarehouse(true);
        $item = Item::factory()->create();
        $this->assertSame([['1150', '5.00']], $this->split($item, '5.00'));

        $balances = [
            (new StockBalance)->forceFill(['location_id' => $this->stock->id, 'qty_on_hand' => '0.0000']),
            (new StockBalance)->forceFill(['location_id' => $this->cebu->id, 'qty_on_hand' => '-2.0000']),
        ];
        $parts = app(ChartResolver::class)->inventorySplit($item, BigDecimal::of('5.00'), $balances);
        $this->assertSame([['1150', '5.00']], array_map(fn (array $part): array => [$part[0], (string) $part[1]], $parts));

        // Stock only in Cebu: one part, on the Cebu account.
        $this->receive($item, '3', '2', $this->cebu);
        $this->assertSame([['1171', '5.00']], $this->split($item, '5.00'));
    }

    public function test_with_the_toggle_off_a_standard_cost_change_posts_one_entry_as_before(): void
    {
        $this->perWarehouse(false);
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($item, '1', '10');
        $this->receive($item, '2', '10', $this->cebu);

        app(StandardCostService::class)->change($item, '12.5', $this->manager);

        $this->assertSame([['1150', '5189', '7.5000']], $this->standardCostEntries($item));
        $this->assertSame([['1150', '0.0010']], $this->split($item, '0.0010'));
    }
}
