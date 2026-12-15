<?php

namespace Tests\Feature\Accounting;

use App\Accounting\ChartBootstrapper;
use App\Accounting\ChartResolver;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\LedgerMode;
use App\Accounting\Enums\MappingScope;
use App\Models\AccountingSetting;
use App\Models\AccountRoleMapping;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class AccountCodeMigrationTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installLegacyAccountColumns();
        $this->setUpInventory();
    }

    private function account(string $code): GlAccount
    {
        return GlAccount::query()->where('company_id', Company::current()->id)->where('code', $code)->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    private function journalSnapshot(): array
    {
        return DB::table('inventory_journal_entries')->orderBy('id')
            ->get(['id', 'entry_date', 'debit_account', 'credit_account', 'amount', 'status'])
            ->map(fn (object $row): array => (array) $row)
            ->all();
    }

    public function test_seeded_defaults_reproduce_todays_codes_for_an_existing_company(): void
    {
        $chart = app(ChartResolver::class);
        $expected = [
            'inventory' => '1150', 'cogs' => '5100', 'grni' => '2110', 'adjustment' => '5190', 'loss' => '5191', 'wip' => '1160',
            'dropship_clearing' => '2115', 'ppv' => '5180', 'ap' => '2100', 'input_vat' => '1410', 'ewt_payable' => '2160',
            'accrued_landed_cost' => '2120', 'asset_clearing' => '1590', 'opening_balance' => '3900', 'write_down' => '5195',
            'write_down_allowance' => '1149', 'production_variance' => '5185',
        ];

        foreach ($expected as $role => $code) {
            $this->assertSame($code, $chart->code($role), $role);
        }

        $this->assertSame('2110', PurchasingSetting::current()->account('grni'));
        $this->assertSame('1150', InventorySetting::current()->defaultAccounts()['inventory']);
        // Companies that existed before the chart keep exporting CSV.
        $this->assertSame(LedgerMode::ExternalCsv, AccountingSetting::current()->ledger_mode);
    }

    public function test_a_company_created_later_defaults_to_the_built_in_ledger(): void
    {
        $companyId = DB::table('companies')->insertGetId(['name' => 'Second company', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(LedgerMode::BuiltIn, AccountingSetting::forCompany($companyId)->ledger_mode);
    }

    public function test_the_migration_imports_every_code_copies_overrides_and_backfills_ids_idempotently(): void
    {
        $this->receive(Item::factory()->create(), '4', '12.5');
        $category = ItemCategory::factory()->create();
        $expired = ReasonCode::query()->where('code', 'EXP')->firstOrFail();
        $companyId = Company::current()->id;

        // The state before the chart existed: codes only, written straight to the tables.
        DB::table('inventory_journal_entries')->update(['debit_account_id' => null, 'credit_account_id' => null]);
        DB::table('inventory_journal_entries')->where('debit_account', '1150')->limit(1)->update(['credit_account' => '2999']);
        DB::table('account_role_mappings')->delete();
        DB::table('gl_accounts')->update(['parent_id' => null]);
        DB::table('gl_accounts')->delete();
        DB::table('accounting_settings')->delete();
        DB::table('item_categories')->where('id', $category->id)->update(['inventory_account' => '1999']);
        DB::table('reason_codes')->where('id', $expired->id)->update(['gl_account' => '5199']);
        DB::table('inventory_settings')->where('company_id', $companyId)->update(['default_accounts' => json_encode(['grni' => '2111'])]);
        $journals = $this->journalSnapshot();

        $stats = app(ChartBootstrapper::class)->migrateCompany(Company::current());

        $this->assertGreaterThan(0, $stats['accounts_added']);
        $this->assertSame(['1999', '2111', '2999', '5199'], GlAccount::query()->where('status', AccountStatus::NeedsReview)->orderBy('code')->pluck('code')->all());
        // Four unknown codes plus 2115 (drop-ship clearing in use today, outside the Manufacturing profile).
        $this->assertSame(5, $stats['imported']);
        $this->assertSame(AccountStatus::Active, $this->account('2115')->status);
        $this->assertGreaterThan(0, $stats['lines_linked']);
        $this->assertSame(LedgerMode::ExternalCsv, AccountingSetting::current()->ledger_mode);

        foreach (['1999' => AccountType::Asset, '2999' => AccountType::Liability, '5199' => AccountType::CostOfSales, '2111' => AccountType::Liability] as $code => $type) {
            $imported = $this->account($code);
            $this->assertSame("Imported {$code}", $imported->name);
            $this->assertSame($type, $imported->type);
            $this->assertSame(AccountStatus::NeedsReview, $imported->status);
        }

        $mapping = fn (string $role, MappingScope $scope, int $scopeId): ?int => AccountRoleMapping::query()
            ->where(['company_id' => $companyId, 'role' => $role, 'scope_type' => $scope, 'scope_id' => $scopeId])->value('gl_account_id');
        $this->assertSame($this->account('2111')->id, $mapping('grni', MappingScope::Company, 0));
        $this->assertSame($this->account('1150')->id, $mapping('inventory', MappingScope::Company, 0));
        $this->assertSame($this->account('1999')->id, $mapping('inventory', MappingScope::ItemCategory, $category->id));
        $this->assertSame($this->account('5199')->id, $mapping('loss', MappingScope::ReasonCode, $expired->id));

        // Every line is linked by code; amounts, dates, codes and statuses are untouched.
        $this->assertSame(0, DB::table('inventory_journal_entries')->whereNull('debit_account_id')->orWhereNull('credit_account_id')->count());
        $this->assertSame($this->account('2999')->id, DB::table('inventory_journal_entries')->where('credit_account', '2999')->value('credit_account_id'));
        $this->assertSame($journals, $this->journalSnapshot());

        // A second run changes nothing.
        $accounts = GlAccount::query()->count();
        $mappings = AccountRoleMapping::query()->count();
        $this->assertSame(['accounts_added' => 0, 'imported' => 0, 'mappings_added' => 0, 'lines_linked' => 0], app(ChartBootstrapper::class)->migrateCompany(Company::current()));
        $this->assertSame($accounts, GlAccount::query()->count());
        $this->assertSame($mappings, AccountRoleMapping::query()->count());
        $this->assertSame($journals, $this->journalSnapshot());
    }
}
