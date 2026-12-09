<?php

namespace Tests\Feature\Accounting;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\BankAccountStatus;
use App\Models\AccountingSetting;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\InventorySetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class AccountingSettingsLedgerTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
        $this->withoutVite();
        $this->admin = User::factory()->admin()->create();
    }

    /** @return array<string, mixed> */
    private function settings(array $patch = []): array
    {
        return ['ledger_mode' => 'built_in', 'fiscal_year_start_month' => 1, 'per_warehouse_accounts' => false, ...$patch];
    }

    private function frozen(): ?string
    {
        $value = DB::table('inventory_settings')->where('company_id', Company::current()->id)->value('stock_frozen_until');

        return is_string($value) ? substr($value, 0, 10) : null;
    }

    private function subAccount(string $code, ?string $parent = '1010'): GlAccount
    {
        return GlAccount::query()->create([
            'company_id' => Company::current()->id, 'code' => $code, 'name' => 'Bank '.$code, 'type' => AccountType::Asset,
            'normal_balance' => AccountType::Asset->normalBalance(),
            'parent_id' => $parent === null ? null : GlAccount::query()->where('company_id', Company::current()->id)->where('code', $parent)->value('id'),
            'is_header' => false, 'is_control' => false, 'status' => AccountStatus::Active,
        ]);
    }

    public function test_closing_the_books_moves_the_stock_freeze_and_can_be_reopened(): void
    {
        InventorySetting::current();
        $closed = CarbonImmutable::today()->subDays(10);

        $this->actingAs($this->admin)->put(route('accounting.settings.update'), $this->settings(['books_closed_until' => $closed->toDateString()]))
            ->assertSessionHasNoErrors();
        $this->assertSame($closed->toDateString(), AccountingSetting::current()->books_closed_until?->toDateString());
        $this->assertSame($closed->toDateString(), $this->frozen());

        $this->actingAs($this->admin)->put(route('accounting.settings.update'), $this->settings(['books_closed_until' => CarbonImmutable::today()->addDay()->toDateString()]))
            ->assertSessionHasErrors(['books_closed_until' => 'The books cannot be closed for a future date.']);

        // A save without the field leaves the date alone.
        $this->actingAs($this->admin)->put(route('accounting.settings.update'), $this->settings())->assertSessionHasNoErrors();
        $this->assertSame($closed->toDateString(), AccountingSetting::current()->books_closed_until?->toDateString());

        // Reopening (an earlier date, then none) keeps the stock freeze.
        $this->actingAs($this->admin)->put(route('accounting.settings.update'), $this->settings(['books_closed_until' => $closed->subDays(5)->toDateString()]))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('accounting.settings.update'), $this->settings(['books_closed_until' => '']))->assertSessionHasNoErrors();
        $this->assertNull(AccountingSetting::current()->books_closed_until);
        $this->assertSame($closed->toDateString(), $this->frozen());
    }

    public function test_bank_accounts_are_added_edited_and_shown_masked(): void
    {
        $gl = $this->subAccount('1011');

        $this->actingAs($this->admin)->post(route('accounting.bank-accounts.store'), [
            'code' => 'bdo-ca', 'name' => 'Current', 'bank_name' => 'BDO Unibank', 'account_number' => '0012 3456 1234',
            'currency' => 'PHP', 'gl_account_id' => $gl->id, 'next_check_no' => '4513', 'is_default' => true,
        ])->assertSessionHasNoErrors();

        $bank = BankAccount::query()->firstOrFail();
        $this->assertSame('BDO-CA', $bank->code);
        $this->assertSame(4513, $bank->next_check_no);
        $this->assertSame($bank->id, AccountingSetting::current()->default_bank_account_id);

        $this->actingAs($this->admin)->get(route('accounting.settings.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('bankAccounts.0.masked_number', '••1234')
                ->where('bankAccounts.0.gl_account', '1011')
                ->where('bankAccounts.0.is_default', true)
                ->where('bankGlOptions', [['id' => $gl->id, 'code' => '1011', 'name' => 'Bank 1011']]));

        // The default cannot be archived.
        $payload = ['code' => 'BDO-CA', 'name' => 'Current', 'bank_name' => 'BDO Unibank', 'account_number' => '0012 3456 1234', 'gl_account_id' => $gl->id];
        $this->actingAs($this->admin)->put(route('accounting.bank-accounts.update', $bank), [...$payload, 'status' => 'archived'])->assertSessionHasErrors('status');
        $this->actingAs($this->admin)->put(route('accounting.bank-accounts.update', $bank), [...$payload, 'status' => 'archived', 'is_default' => false])->assertSessionHasErrors('status');

        $other = $this->subAccount('1012');
        $this->actingAs($this->admin)->post(route('accounting.bank-accounts.store'), [
            'code' => 'MBT-SA', 'name' => 'Savings', 'bank_name' => 'Metrobank', 'account_number' => '5678', 'gl_account_id' => $other->id, 'is_default' => true,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->put(route('accounting.bank-accounts.update', $bank), [...$payload, 'status' => 'archived'])->assertSessionHasNoErrors();
        $this->assertSame(BankAccountStatus::Archived, $bank->refresh()->status);
    }

    public function test_a_bank_account_needs_its_own_cash_in_bank_sub_account_and_a_unique_code(): void
    {
        $gl = $this->subAccount('1011');
        $outside = $this->subAccount('1099', null);
        $base = ['name' => 'Current', 'bank_name' => 'BDO', 'account_number' => '1234'];

        $this->actingAs($this->admin)->post(route('accounting.bank-accounts.store'), [...$base, 'code' => 'A', 'gl_account_id' => $outside->id])->assertSessionHasErrors('gl_account_id');
        $header = GlAccount::query()->where('company_id', Company::current()->id)->where('code', '1010')->value('id');
        $this->actingAs($this->admin)->post(route('accounting.bank-accounts.store'), [...$base, 'code' => 'A', 'gl_account_id' => $header])->assertSessionHasErrors('gl_account_id');

        $this->actingAs($this->admin)->post(route('accounting.bank-accounts.store'), [...$base, 'code' => 'A', 'gl_account_id' => $gl->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('accounting.bank-accounts.store'), [...$base, 'code' => 'a', 'gl_account_id' => $this->subAccount('1012')->id])->assertSessionHasErrors('code');
        $this->actingAs($this->admin)->post(route('accounting.bank-accounts.store'), [...$base, 'code' => 'B', 'gl_account_id' => $gl->id])->assertSessionHasErrors('gl_account_id');

        $this->assertSame(1, BankAccount::query()->count());
    }

    public function test_bank_accounts_need_the_settings_key(): void
    {
        $accountant = User::factory()->withRole('accountant')->create();
        $this->actingAs($accountant)->post(route('accounting.bank-accounts.store'), [])->assertForbidden();
    }
}
