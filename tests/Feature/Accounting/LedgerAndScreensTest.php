<?php

namespace Tests\Feature\Accounting;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\LedgerMode;
use App\Inventory\Enums\JournalStatus;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournal;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ReasonCode;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class LedgerAndScreensTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
        $this->withoutVite();
        $this->accountant = User::factory()->withRole('accountant')->create();
        config(['inventory.gl_driver' => null]);
    }

    private function ledger(LedgerMode $mode): void
    {
        AccountingSetting::current()->forceFill(['ledger_mode' => $mode])->save();
    }

    private function purchaseEntry(string $debit, string $credit): int
    {
        return DB::table('purchase_journal_entries')->insertGetId([
            'company_id' => Company::current()->id,
            'source_type' => SupplierInvoice::class,
            'source_id' => 999,
            'entry_date' => now()->toDateString(),
            'debit_account' => $debit,
            'credit_account' => $credit,
            'amount' => '250.0000',
            'memo' => 'Freight bill',
            'status' => JournalStatus::Pending->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_post_to_gl_follows_the_ledger_mode(): void
    {
        $this->receive(Item::factory()->create(), '2', '10');

        $this->actingAs($this->accountant)->get(route('accounting.journals.index'))->assertInertia(fn (Assert $page) => $page->where('gl.enabled', false));
        $this->actingAs($this->accountant)->post(route('accounting.journals.post-to-gl'))->assertSessionHasErrors('journals');

        $this->ledger(LedgerMode::BuiltIn);
        $this->actingAs($this->accountant)->get(route('accounting.journals.index'))->assertInertia(fn (Assert $page) => $page->where('gl.enabled', true));
        $this->actingAs($this->accountant)->post(route('accounting.journals.post-to-gl'))->assertSessionHasNoErrors();
        $this->assertSame(1, GlJournal::query()->count());

        // INVENTORY_GL_DRIVER still overrides the setting in tests.
        config(['inventory.gl_driver' => 'none']);
        $this->actingAs($this->accountant)->get(route('accounting.journals.index'))->assertInertia(fn (Assert $page) => $page->where('gl.enabled', false));
    }

    public function test_an_account_that_needs_review_blocks_post_to_gl_but_not_document_posting(): void
    {
        $this->ledger(LedgerMode::BuiltIn);
        GlAccount::query()->where('company_id', Company::current()->id)->where('code', '2110')->update(['status' => AccountStatus::NeedsReview->value]);

        $this->receive(Item::factory()->create(), '2', '10');
        $this->assertSame(1, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());

        $this->actingAs($this->accountant)->post(route('accounting.journals.post-to-gl'))
            ->assertSessionHasErrors(['journals' => 'Account 2110 is not ready for posting (archived, header or needs review). Fix it in the chart of accounts first.']);
        $this->assertSame(0, GlJournal::query()->count());
        $this->assertSame(1, InventoryJournalEntry::query()->where('status', JournalStatus::Pending)->count());
    }

    public function test_the_source_filter_lists_inventory_and_purchasing_entries_with_chart_names(): void
    {
        $this->receive(Item::factory()->create(), '2', '10');
        $this->purchaseEntry('6420', '2120');

        $this->actingAs($this->accountant)->get(route('accounting.journals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 2)
                ->where('statusCounts.all', 2)
                ->where('handOverPending', 2)
                ->where('sources', [['value' => 'inventory', 'label' => 'Inventory'], ['value' => 'purchasing', 'label' => 'Purchasing'], ['value' => 'manual', 'label' => 'Manual']]));

        $this->actingAs($this->accountant)->get(route('accounting.journals.index', ['source' => 'purchasing']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 1)
                ->where('filters.source', 'purchasing')
                ->where('entries.data.0.kind', 'purchasing')
                ->where('entries.data.0.selectable', true)
                ->where('entries.data.0.debit', ['code' => '6420', 'name' => 'Not in chart'])
                ->where('entries.data.0.credit', ['code' => '2120', 'name' => 'Accrued freight / import costs']));

        $this->actingAs($this->accountant)->get(route('accounting.journals.index', ['source' => 'inventory']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 1)
                ->where('entries.data.0.kind', 'inventory')
                ->where('entries.data.0.selectable', true));

        // Export hands over purchase entries too (the accountant holds purchasing.prices.view).
        $this->actingAs($this->accountant)->post(route('accounting.journals.export-csv'))->assertSessionHasNoErrors();
        $this->assertSame(JournalStatus::Exported->value, DB::table('purchase_journal_entries')->value('status'));
    }

    public function test_accounting_settings_are_admin_only_and_saved(): void
    {
        $this->actingAs($this->accountant)->get(route('accounting.settings.edit'))->assertForbidden();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('accounting.settings.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounting/settings')
                ->where('settings.ledger_mode', 'external_csv')
                ->where('profile.value', 'manufacturing')
                ->where('chart.missing', 0));

        $this->actingAs($admin)->put(route('accounting.settings.update'), ['ledger_mode' => 'nope', 'fiscal_year_start_month' => 13, 'per_warehouse_accounts' => true])
            ->assertSessionHasErrors(['ledger_mode', 'fiscal_year_start_month']);
        $this->actingAs($admin)->put(route('accounting.settings.update'), ['ledger_mode' => 'built_in', 'fiscal_year_start_month' => 7, 'per_warehouse_accounts' => true])
            ->assertSessionHasNoErrors();

        $settings = AccountingSetting::current();
        $this->assertSame(LedgerMode::BuiltIn, $settings->ledger_mode);
        $this->assertSame(7, $settings->fiscal_year_start_month);
        $this->assertTrue($settings->per_warehouse_accounts);
        $this->actingAs($admin)->get(route('accounting.mapping.index'))->assertInertia(fn (Assert $page) => $page->where('perWarehouse', true)->has('warehouses', 1));
    }

    public function test_category_and_reason_code_accounts_are_picked_from_the_chart(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->post(route('inventory.categories.store'), ['name' => 'Goods', 'code' => 'GD', 'inventory_account' => '5100'])
            ->assertSessionHasErrors(['inventory_account' => 'inventory needs a postable Asset account.']);
        $this->post(route('inventory.categories.store'), ['name' => 'Goods', 'code' => 'GD', 'inventory_account' => '1234'])
            ->assertSessionHasErrors(['inventory_account' => 'Choose an account from the chart of accounts.']);
        $this->post(route('inventory.reason-codes.store'), ['code' => 'SMP', 'name' => 'Samples', 'affects' => 'adjustment', 'gl_account' => '1150'])
            ->assertSessionHasErrors(['gl_account' => 'adjustment needs a postable Cost of sales or Expense account.']);
        $this->post(route('inventory.reason-codes.store'), ['code' => 'SMP', 'name' => 'Samples', 'affects' => 'adjustment', 'gl_account' => '6060'])
            ->assertSessionHasNoErrors();

        $this->get(route('inventory.reason-codes.index'))->assertInertia(fn (Assert $page) => $page->has('glAccounts'));
        $this->get(route('inventory.categories.index'))->assertInertia(fn (Assert $page) => $page->has('chartAccounts.inventory'));
    }

    public function test_purchasing_settings_and_valuation_read_accounts_from_the_mapping(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('purchasing.settings.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('accounts.0', ['role' => 'ap', 'label' => 'Accounts payable', 'code' => '2100', 'name' => 'Accounts payable'])->has('accounts', 7));

        $this->actingAs($admin)->get(route('inventory.reports.valuation'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('kpis.gl_accounts', '1150, 1160'));
    }

    public function test_purchase_entries_need_the_purchase_price_key(): void
    {
        $this->receive(Item::factory()->create(), '2', '10');
        $this->purchaseEntry('6420', '2120');
        $clerk = User::factory()->create(['role_id' => $this->roleWith(['inventory.reports.view', 'inventory.costs.view'])->id]);

        $this->actingAs($clerk)->get(route('accounting.journals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('entries.data', 1)
                ->where('entries.data.0.kind', 'inventory')
                ->where('statusCounts.all', 1)
                ->where('filters.source', 'inventory')
                ->where('sources', [['value' => 'inventory', 'label' => 'Inventory']]));
        $this->actingAs($clerk)->get(route('accounting.journals.index', ['source' => 'purchasing']))
            ->assertInertia(fn (Assert $page) => $page->has('entries.data', 1)->where('entries.data.0.kind', 'inventory'));

        // The accountant holds purchasing.prices.view and sees both.
        $this->actingAs($this->accountant)->get(route('accounting.journals.index'))
            ->assertInertia(fn (Assert $page) => $page->has('entries.data', 2)->has('sources', 3));
    }

    public function test_an_edit_only_validates_the_account_columns_that_changed(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $category = ItemCategory::factory()->create(['code' => 'OLD']);
        // A code saved before the chart pickers (wrong type for inventory).
        DB::table('item_categories')->where('id', $category->id)->update(['inventory_account' => '5100']);

        $this->put(route('inventory.categories.update', $category), ['name' => 'Renamed', 'code' => 'OLD', 'status' => 'active', 'inventory_account' => '5100'])->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $category->fresh()?->name);
        $this->put(route('inventory.categories.update', $category), ['name' => 'Renamed', 'code' => 'OLD', 'status' => 'active', 'inventory_account' => '5190'])
            ->assertSessionHasErrors(['inventory_account' => 'inventory needs a postable Asset account.']);

        $reason = ReasonCode::factory()->create(['code' => 'OLDR', 'affects' => 'adjustment']);
        DB::table('reason_codes')->where('id', $reason->id)->update(['gl_account' => '1150']);
        $this->put(route('inventory.reason-codes.update', $reason), ['code' => 'OLDR', 'name' => 'Renamed', 'affects' => 'adjustment', 'gl_account' => '1150', 'status' => 'active'])->assertSessionHasNoErrors();
        // A new role (scrap → loss) validates the code again.
        $this->put(route('inventory.reason-codes.update', $reason), ['code' => 'OLDR', 'name' => 'Renamed', 'affects' => 'scrap', 'gl_account' => '1150', 'status' => 'active'])
            ->assertSessionHasErrors(['gl_account' => 'loss needs a postable Cost of sales or Expense account.']);
    }
}
