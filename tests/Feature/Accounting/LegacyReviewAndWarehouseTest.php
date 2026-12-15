<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountMapper;
use App\Accounting\AccountRoles;
use App\Accounting\ChartBootstrapper;
use App\Accounting\ChartResolver;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\LedgerMode;
use App\Accounting\Enums\MappingScope;
use App\Accounting\LegacyReview;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Models\AccountingSetting;
use App\Models\AccountRoleMapping;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Location;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Purchasing\Enums\PurchasingProfile;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class LegacyReviewAndWarehouseTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installLegacyAccountColumns();
        $this->setUpInventory();
        $this->withoutVite();
        $this->accountant = User::factory()->withRole('accountant')->create();
    }

    private function account(string $code, ?int $companyId = null): GlAccount
    {
        return GlAccount::query()->where('company_id', $companyId ?? Company::current()->id)->where('code', $code)->firstOrFail();
    }

    /** Wipes the chart so migrateCompany() sees the state from before the module (codes only). */
    private function beforeTheChart(): void
    {
        DB::table('inventory_journal_entries')->update(['debit_account_id' => null, 'credit_account_id' => null]);
        DB::table('account_role_mappings')->delete();
        DB::table('gl_accounts')->update(['parent_id' => null]);
        DB::table('gl_accounts')->delete();
        DB::table('accounting_settings')->delete();
    }

    public function test_non_digit_legacy_codes_and_conflicting_overrides_are_listed_for_review(): void
    {
        Log::spy();
        $companyId = Company::current()->id;
        PurchasingSetting::current();
        $category = ItemCategory::factory()->create(['name' => 'Spices']);
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $this->beforeTheChart();
        DB::table('item_categories')->where('id', $category->id)->update(['inventory_account' => 'INV-A']);
        DB::table('reason_codes')->where('id', $reason->id)->update(['gl_account' => 'LOSS']);
        DB::table('inventory_settings')->where('company_id', $companyId)->update(['default_accounts' => json_encode(['cogs' => 'X1', 'grni' => '2111'])]);
        DB::table('purchasing_settings')->where('company_id', $companyId)->update(['default_accounts' => json_encode(['grni' => '2112'])]);

        app(ChartBootstrapper::class)->migrateCompany(Company::current());

        // Resolution falls back to the parents or the company default; the conflict keeps Inventory's value.
        $chart = app(ChartResolver::class);
        $this->assertSame('1150', $chart->code('inventory', $category->fresh()));
        $this->assertSame('5191', $chart->code('loss', null, $reason->id));
        $this->assertSame('5100', $chart->code('cogs'));
        $this->assertSame('2111', $chart->code('grni'));
        $this->assertSame([
            "Inventory settings used account 'X1', which is not a valid chart code. Map cogs for it.",
            "Purchasing settings used account '2112' for grni, but 2111 from Inventory settings was kept. Check the mapping of grni.",
            "Item category Spices used account 'INV-A', which is not a valid chart code. Map inventory for it.",
            "Reason code DMG used account 'LOSS', which is not a valid chart code. Map loss for it.",
        ], $this->messages());
        Log::shouldHaveReceived('warning')->times(4);

        // A second run adds nothing to the list.
        app(ChartBootstrapper::class)->migrateCompany(Company::current());
        $this->assertCount(4, LegacyReview::open($companyId));

        $this->actingAs($this->accountant)->get(route('accounting.mapping.index'))
            ->assertInertia(fn (Assert $page) => $page->has('reviewItems', 4)->where('reviewItems.2.role', 'inventory'));

        // Mapping the role for the scope settles the item; "Keep current mapping" dismisses one.
        $this->actingAs($this->accountant)->put(route('accounting.mapping.update'), [
            'mappings' => [['role' => 'inventory', 'scope_type' => 'item_category', 'scope_id' => $category->id, 'gl_account_id' => $this->account('1140')->id]],
        ])->assertSessionHasNoErrors();
        $grni = collect(LegacyReview::open($companyId))->firstWhere('role', 'grni');
        $this->actingAs($this->accountant)->post(route('accounting.mapping.dismiss-review'), ['key' => $grni['key'] ?? ''])->assertSessionHasNoErrors();
        $this->actingAs($this->accountant)->post(route('accounting.mapping.dismiss-review'), ['key' => $grni['key'] ?? ''])->assertSessionHasErrors('review');

        $this->assertSame(['cogs', 'loss'], array_column(LegacyReview::open($companyId), 'role'));
    }

    public function test_a_non_digit_code_written_later_drops_the_override_and_is_listed(): void
    {
        $category = ItemCategory::factory()->create(['name' => 'Packaging', 'inventory_account' => '1140']);
        $this->assertSame('1140', app(ChartResolver::class)->code('inventory', $category));

        $category->forceFill(['inventory_account' => 'PK-1'])->save();

        $this->assertSame('1150', app(ChartResolver::class)->code('inventory', $category->fresh()));
        $this->assertSame(["Item category Packaging used account 'PK-1', which is not a valid chart code. Map inventory for it."], $this->messages());
    }

    public function test_a_company_created_later_can_resolve_every_role_whatever_its_profile(): void
    {
        foreach (PurchasingProfile::cases() as $profile) {
            $companyId = DB::table('companies')->insertGetId(['name' => "Fresh {$profile->value}", 'created_at' => now(), 'updated_at' => now()]);
            DB::table('purchasing_settings')->insert(['company_id' => $companyId, 'business_profile' => $profile->value, 'features' => '[]', 'created_at' => now(), 'updated_at' => now()]);

            app(ChartBootstrapper::class)->ensureForCompany(Company::query()->findOrFail($companyId));

            $this->assertSame(LedgerMode::BuiltIn, AccountingSetting::forCompany($companyId)->ledger_mode);

            foreach (AccountRoles::all() as $role) {
                $code = $role->codeFor($profile);

                if ($code === null) {
                    continue;
                }

                $accountId = AccountRoleMapping::query()->where(['company_id' => $companyId, 'role' => $role->key, 'scope_type' => MappingScope::Company])->value('gl_account_id');
                $this->assertNotNull($accountId, "{$profile->value}: {$role->key} has no account.");
                $account = GlAccount::query()->findOrFail($accountId);
                $this->assertSame($code, $account->code, "{$profile->value}: {$role->key}");
                $this->assertTrue($account->isPostable(), "{$profile->value}: {$role->key} → {$code} is not postable.");
                $this->assertTrue($role->accepts($account->type), "{$profile->value}: {$role->key} → {$code} has the wrong type.");
            }
        }

        $this->assertSame('2115', $this->account('2115', (int) Company::query()->where('name', 'Fresh manufacturing')->value('id'))->code);
        $this->assertSame(AccountStatus::Active, $this->account('1160', (int) Company::query()->where('name', 'Fresh retail')->value('id'))->status);
    }

    public function test_a_vendor_return_clears_the_warehouse_inventory_account_the_receipt_debited(): void
    {
        AccountingSetting::current()->forceFill(['per_warehouse_accounts' => true])->save();
        $branch = Warehouse::factory()->create(['company_id' => Company::current()->id]);
        $branchStock = Location::query()->create(['company_id' => Company::current()->id, 'warehouse_id' => $branch->id, 'code' => 'CTA/STOCK', 'name' => 'Cainta stock', 'type' => LocationType::Internal]);
        $cainta = GlAccount::query()->create(['company_id' => Company::current()->id, 'code' => '1171', 'name' => 'Inventory – Cainta', 'type' => AccountType::Asset, 'normal_balance' => AccountType::Asset->normalBalance(), 'status' => AccountStatus::Active]);
        app(AccountMapper::class)->set(Company::current()->id, 'inventory', MappingScope::Warehouse, $branch->id, $cainta);
        $item = Item::factory()->create();

        $receipt = $this->receive($item, '10', '10', $branchStock);
        $return = $this->postDocument($this->draft(DocumentType::VendorReturn, [[
            'item_id' => $item->id, 'qty' => '4', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10',
        ]], ['from_location_id' => $branchStock->id], $this->manager));

        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $receipt->id, 'debit_account' => '1171', 'credit_account' => '2110', 'amount' => '100.0000']);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $return->id, 'debit_account' => '2110', 'credit_account' => '1171', 'amount' => '40.0000']);
        $this->assertDatabaseMissing('inventory_journal_entries', ['stock_document_id' => $return->id, 'credit_account' => '1150']);

        // Splitting a revaluation follows the stock: all of it sits in Cainta.
        $parts = app(ChartResolver::class)->inventorySplit($item, BigDecimal::of('12.50'), StockBalance::query()->where('item_id', $item->id)->get());
        $this->assertCount(1, $parts);
        $this->assertSame(['1171', '12.50'], [$parts[0][0], (string) $parts[0][1]]);
    }

    /** @return list<string> */
    private function messages(): array
    {
        return array_column(LegacyReview::open(Company::current()->id), 'message');
    }
}
