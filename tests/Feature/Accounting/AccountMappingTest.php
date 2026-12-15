<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingException;
use App\Accounting\AccountMapper;
use App\Accounting\AccountRoles;
use App\Accounting\ChartResolver;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\MappingScope;
use App\Inventory\AccountResolver;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Valuation\VarianceAccounts;
use App\Models\AccountingSetting;
use App\Models\AccountRoleMapping;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use InvalidArgumentException;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class AccountMappingTest extends TestCase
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

    private function account(string $code): GlAccount
    {
        return GlAccount::query()->where('company_id', Company::current()->id)->where('code', $code)->firstOrFail();
    }

    private function newAccount(string $code, AccountType $type): GlAccount
    {
        return GlAccount::query()->create([
            'company_id' => Company::current()->id,
            'code' => $code,
            'name' => "Account {$code}",
            'type' => $type,
            'normal_balance' => $type->normalBalance(),
            'status' => AccountStatus::Active,
        ]);
    }

    private function map(string $role, string $scope, int $scopeId, ?GlAccount $account): TestResponse
    {
        return $this->actingAs($this->accountant)->put(route('accounting.mapping.update'), [
            'mappings' => [['role' => $role, 'scope_type' => $scope, 'scope_id' => $scopeId, 'gl_account_id' => $account?->id]],
        ]);
    }

    private function resolve(string $role, ?ItemCategory $category = null, ?int $reasonCodeId = null, ?int $warehouseId = null): string
    {
        $resolved = app(ChartResolver::class)->resolve($role, $category, $reasonCodeId, $warehouseId);

        return $resolved->code().' '.$resolved->source;
    }

    public function test_the_mapping_page_lists_every_role_with_its_company_account(): void
    {
        $this->actingAs($this->accountant)->get(route('accounting.mapping.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounting/mapping/index')
                ->has('roles', count(AccountRoles::all()))
                ->where('roles.0.key', 'inventory')
                ->where('roles.0.account.code', '1150')
                ->where('perWarehouse', false)
                ->where('warehouses', [])
                ->where('can.manage', true));

        $this->actingAs(User::factory()->withRole('finance')->create())->put(route('accounting.mapping.update'), ['mappings' => []])->assertForbidden();
    }

    public function test_saving_refuses_a_wrong_type_a_header_and_an_archived_account(): void
    {
        $this->map('ap', 'company', 0, $this->account('1150'))
            ->assertSessionHasErrors(['mappings.0.gl_account_id' => 'ap needs a postable Liability account.']);
        $this->map('inventory', 'company', 0, $this->account('1010'))
            ->assertSessionHasErrors(['mappings.0.gl_account_id' => 'inventory needs a postable Asset account.']);

        $archived = $this->newAccount('2199', AccountType::Liability);
        $archived->forceFill(['status' => AccountStatus::Archived])->save();
        $this->map('ap', 'company', 0, $archived)->assertSessionHasErrors('mappings.0.gl_account_id');

        $this->assertSame('2100', app(ChartResolver::class)->code('ap'));
    }

    public function test_a_change_is_logged_and_kept_in_step_with_the_legacy_columns(): void
    {
        $category = ItemCategory::factory()->create();
        $finished = $this->newAccount('1145', AccountType::Asset);

        $this->map('inventory', 'item_category', $category->id, $finished)->assertSessionHasNoErrors();

        $this->assertSame('1145', $category->fresh()?->inventory_account);
        $this->assertTrue(ActivityLog::query()->where('event', 'accounting.mapping.updated')->exists());

        // Writing the legacy column (Item category screen) updates the mapping too.
        $category->refresh()->forceFill(['inventory_account' => '1150'])->save();
        $this->assertSame($this->account('1150')->id, AccountRoleMapping::query()->where(['role' => 'inventory', 'scope_type' => MappingScope::ItemCategory, 'scope_id' => $category->id])->value('gl_account_id'));

        $reason = ReasonCode::query()->where('code', 'EXP')->firstOrFail();
        $this->map('loss', 'reason_code', $reason->id, $this->account('1150'))->assertSessionHasErrors(['mappings.0.gl_account_id' => 'loss needs a postable Cost of sales or Expense account.']);
        $samples = $this->newAccount('6065', AccountType::Expense);
        $this->map('loss', 'reason_code', $reason->id, $samples)->assertSessionHasNoErrors();
        $this->assertSame('6065', $reason->fresh()?->gl_account);
    }

    public function test_resolution_order_is_reason_category_parents_warehouse_then_company(): void
    {
        $parent = ItemCategory::factory()->create();
        $child = ItemCategory::factory()->create(['parent_id' => $parent->id]);
        $warehouseId = $this->stock->warehouse_id;
        $mapper = app(AccountMapper::class);
        $companyId = Company::current()->id;

        $this->assertSame('1150 company', $this->resolve('inventory', $child, null, $warehouseId));

        // Warehouse overrides count only while the toggle is on.
        $this->map('inventory', 'warehouse', (int) $warehouseId, $this->newAccount('1171', AccountType::Asset))
            ->assertSessionHasErrors('mappings.0.scope_type');
        AccountingSetting::current()->forceFill(['per_warehouse_accounts' => true])->save();
        $this->map('inventory', 'warehouse', (int) $warehouseId, $this->account('1171'))->assertSessionHasNoErrors();
        $this->assertSame('1171 warehouse', $this->resolve('inventory', $child, null, $warehouseId));

        $mapper->set($companyId, 'inventory', MappingScope::ItemCategory, $parent->id, $this->account('1140'));
        $this->assertSame('1140 parent', $this->resolve('inventory', $child->fresh(), null, $warehouseId));

        $mapper->set($companyId, 'inventory', MappingScope::ItemCategory, $child->id, $this->newAccount('1146', AccountType::Asset));
        $this->assertSame('1146 category', $this->resolve('inventory', $child->fresh(), null, $warehouseId));

        AccountingSetting::current()->forceFill(['per_warehouse_accounts' => false])->save();
        $this->assertSame('1150 company', $this->resolve('inventory', null, null, $warehouseId));

        // Reason codes beat the category for adjustment and loss.
        $reason = ReasonCode::query()->where('code', 'CNT')->firstOrFail();
        $mapper->set($companyId, 'adjustment', MappingScope::ItemCategory, $child->id, $this->account('5191'));
        $mapper->set($companyId, 'adjustment', MappingScope::ReasonCode, $reason->id, $this->account('6060'));
        $this->assertSame('6060 reason', $this->resolve('adjustment', $child->fresh(), $reason->id));
        $this->assertSame('5191 category', $this->resolve('adjustment', $child->fresh()));
        $this->assertSame('5190 company', $this->resolve('adjustment'));

        // The inventory facade keeps its contract: category, parent or company.
        $this->assertSame(['code' => '1146', 'source' => 'category'], app(AccountResolver::class)->forCategory($child->fresh(), AccountRole::Inventory));
    }

    public function test_a_reason_code_override_is_used_when_posting(): void
    {
        $this->features(off: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create();
        $this->receive($item, '10', '20');
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $expired = $this->newAccount('5192', AccountType::CostOfSales);
        app(AccountMapper::class)->set(Company::current()->id, 'loss', MappingScope::ReasonCode, $reason->id, $expired);

        $scrap = $this->postDocument($this->draft(DocumentType::Scrap, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id,
        ]], ['from_location_id' => $this->stock->id, 'reason_code_id' => $reason->id]));

        $this->assertDatabaseHas('inventory_journal_entries', [
            'stock_document_id' => $scrap->id,
            'debit_account' => '5192',
            'debit_account_id' => $this->account('5192')->id,
            'credit_account' => '1150',
            'credit_account_id' => $this->account('1150')->id,
        ]);
    }

    public function test_merged_roles_keep_their_old_keys_as_aliases(): void
    {
        $this->assertSame('accrued_landed_cost', AccountRoles::canonical('freight'));
        $this->assertSame('accrued_landed_cost', AccountRoles::canonical('accrued_import'));
        $this->assertSame('2120', PurchasingSetting::current()->account('freight'));
        $this->assertSame('2120', PurchasingSetting::current()->account('accrued_import'));
        $this->assertSame('2120', PurchasingSetting::current()->account('accrued_landed_cost'));

        // ppv is one role for purchasing, costing and the variance accounts.
        $this->map('ppv', 'company', 0, $this->account('5181'))->assertSessionHasNoErrors();
        $this->assertSame('5181', PurchasingSetting::current()->account('ppv'));
        $this->assertSame('5181', VarianceAccounts::code('ppv'));

        $this->expectException(InvalidArgumentException::class);
        PurchasingSetting::current()->account('not_a_role');
    }

    public function test_a_role_without_an_account_blocks_posting_with_the_mapping_message(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '5', '10');
        AccountRoleMapping::query()->where(['role' => 'cogs', 'scope_type' => MappingScope::Company])->delete();

        try {
            $this->deliver($item, '1');
            $this->fail('Posting should be blocked.');
        } catch (AccountingException $exception) {
            $this->assertSame('No account is mapped to cogs. Map it in Accounting > Account mapping.', $exception->getMessage());
        }

        $this->assertSame('5.0000', $this->onHand($item));
    }
}
