<?php

namespace Tests\Feature\Accounting;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class ChartOfAccountsTest extends TestCase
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
    }

    private function account(string $code): GlAccount
    {
        return GlAccount::query()->where('company_id', Company::current()->id)->where('code', $code)->firstOrFail();
    }

    /** @param  array<string, mixed>  $overrides */
    private function add(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->accountant)->post(route('accounting.accounts.store'), [
            'code' => '6095',
            'name' => 'Meals and entertainment',
            'type' => 'expense',
            'parent_id' => $this->account('6000')->id,
            ...$overrides,
        ]);
    }

    public function test_the_chart_lists_the_seeded_profile_with_roles_and_stats(): void
    {
        $this->actingAs($this->accountant)->get(route('accounting.accounts.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounting/chart/index')
                ->where('stats.needs_review', 0)
                ->where('stats.unmapped_roles', 0)
                ->where('profile.value', 'manufacturing')
                ->where('roles.0', ['key' => 'inventory', 'note' => null, 'code' => '1150'])
                ->where('can', ['manage' => true, 'load' => true]));

        $finance = User::factory()->withRole('finance')->create();
        $this->actingAs($finance)->get(route('accounting.accounts.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can', ['manage' => false, 'load' => false]));
        $this->actingAs($finance)->post(route('accounting.accounts.store'), ['code' => '6095', 'name' => 'X', 'type' => 'expense'])->assertForbidden();
        $this->actingAs(User::factory()->withRole('viewer')->create())->get(route('accounting.accounts.index'))->assertForbidden();
    }

    public function test_codes_are_digits_only_up_to_ten_and_unique(): void
    {
        $this->add(['code' => '60A5'])->assertSessionHasErrors('code');
        $this->add(['code' => '12345678901'])->assertSessionHasErrors('code');
        $this->add(['code' => '1150'])->assertSessionHasErrors('code');
        $this->add(['parent_id' => $this->account('1150')->id])->assertSessionHasErrors('parent_id');

        $this->add()->assertSessionHasNoErrors()->assertRedirect(route('accounting.accounts.index'));
        $account = $this->account('6095');
        $this->assertSame(AccountType::Expense, $account->type);
        $this->assertSame(AccountStatus::Active, $account->status);
        $this->assertSame($this->account('6000')->id, $account->parent_id);
        $this->assertTrue(ActivityLog::query()->where('event', 'accounting.account.created')->exists());
    }

    public function test_a_child_code_outside_its_parent_prefix_is_saved_with_a_warning(): void
    {
        $this->add(['code' => '7100', 'name' => 'Odd numbering'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data.message', fn (string $message) => str_contains($message, "Code 7100 does not start with its parent's code 6000. Saved anyway; check the numbering."));

        $this->assertSame($this->account('6000')->id, $this->account('7100')->parent_id);
    }

    public function test_the_code_locks_after_the_first_journal_line_but_the_name_can_change(): void
    {
        $this->receive(Item::factory()->create(), '2', '10');
        $inventory = $this->account('1150');
        $payload = ['code' => '1151', 'name' => 'Raw materials', 'type' => 'asset', 'parent_id' => $inventory->parent_id];

        $this->actingAs($this->accountant)->put(route('accounting.accounts.update', $inventory), $payload)
            ->assertSessionHasErrors(['code' => 'The code of 1150 is locked: journal lines already use it. You can still rename the account.']);

        $this->actingAs($this->accountant)->put(route('accounting.accounts.update', $inventory), [...$payload, 'code' => '1150'])->assertSessionHasNoErrors();
        $this->assertSame('Raw materials', $inventory->fresh()?->name);

        // An unused account can still change its code.
        $this->add()->assertSessionHasNoErrors();
        $this->actingAs($this->accountant)->put(route('accounting.accounts.update', $this->account('6095')), ['code' => '6096', 'name' => 'Meals', 'type' => 'expense'])->assertSessionHasNoErrors();
        $this->assertSame('Meals', $this->account('6096')->name);
    }

    public function test_a_type_change_must_still_fit_the_mapped_roles(): void
    {
        $this->actingAs($this->accountant)->put(route('accounting.accounts.update', $this->account('2110')), ['code' => '2110', 'name' => 'GRNI', 'type' => 'expense'])
            ->assertSessionHasErrors(['type' => 'grni needs a postable Liability account. Map it to another account before changing the type.']);
    }

    public function test_archive_needs_no_pending_or_posted_lines_and_no_mapped_role(): void
    {
        $this->receive(Item::factory()->create(), '2', '10');

        $this->actingAs($this->accountant)->post(route('accounting.accounts.archive', $this->account('1150')))
            ->assertSessionHasErrors(['account' => 'Account 1150 has pending or posted journal lines. Only an account at zero balance can be archived.']);
        $this->actingAs($this->accountant)->post(route('accounting.accounts.archive', $this->account('5100')))
            ->assertSessionHasErrors(['account' => 'Account 5100 is mapped to cogs. Map those roles to another account first.']);

        $this->add()->assertSessionHasNoErrors();
        $this->actingAs($this->accountant)->post(route('accounting.accounts.archive', $this->account('6095')))->assertSessionHasNoErrors();
        $this->assertSame(AccountStatus::Archived, $this->account('6095')->status);
    }

    public function test_a_needs_review_account_is_reviewed_from_the_chart(): void
    {
        $imported = GlAccount::query()->create([
            'company_id' => Company::current()->id,
            'code' => '5199',
            'name' => 'Imported 5199',
            'type' => AccountType::CostOfSales,
            'normal_balance' => AccountType::CostOfSales->normalBalance(),
            'status' => AccountStatus::NeedsReview,
        ]);

        $this->actingAs($this->accountant)->get(route('accounting.accounts.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.needs_review', 1)
                ->where('review.0.code', '5199'));

        $this->actingAs($this->accountant)->post(route('accounting.accounts.review', $imported), ['name' => 'Samples written off', 'type' => 'expense'])->assertSessionHasNoErrors();

        $imported->refresh();
        $this->assertSame(AccountStatus::Active, $imported->status);
        $this->assertSame(AccountType::Expense, $imported->type);
        $this->assertSame('Samples written off', $imported->name);
        $this->actingAs($this->accountant)->post(route('accounting.accounts.review', $imported), ['name' => 'Again', 'type' => 'expense'])->assertSessionHasErrors('account');
    }

    public function test_loading_the_default_chart_only_adds_missing_accounts(): void
    {
        $count = GlAccount::query()->count();
        $this->add()->assertSessionHasNoErrors();
        $this->account('1020')->delete();

        $this->actingAs($this->accountant)->post(route('accounting.accounts.load-default'))
            ->assertSessionHas('inertia.flash_data.message', 'Added 1 account from the Manufacturing chart.');
        $this->actingAs($this->accountant)->post(route('accounting.accounts.load-default'))
            ->assertSessionHas('inertia.flash_data.message', 'The chart already has every Manufacturing account.');

        $this->assertSame($count + 1, GlAccount::query()->count());
        $this->assertSame('Meals and entertainment', $this->account('6095')->name);

        // Another profile adds its own accounts (Retail: 1170 inventory) and still deletes nothing.
        $this->actingAs($this->accountant)->post(route('accounting.accounts.load-default'), ['profile' => 'retail'])->assertSessionHasNoErrors();
        $this->assertSame('1150', $this->account('1150')->code);
        $this->account('1170');
    }

    public function test_an_account_cannot_move_under_its_own_sub_account(): void
    {
        $this->add(['code' => '6500', 'name' => 'Travel', 'is_header' => true])->assertSessionHasNoErrors();
        $this->add(['code' => '6510', 'name' => 'Local travel', 'is_header' => true, 'parent_id' => $this->account('6500')->id])->assertSessionHasNoErrors();
        $travel = $this->account('6500');

        $this->actingAs($this->accountant)->put(route('accounting.accounts.update', $travel), ['code' => '6500', 'name' => 'Travel', 'type' => 'expense', 'parent_id' => $this->account('6510')->id])
            ->assertSessionHasErrors(['parent_id' => 'An account cannot sit under one of its own sub-accounts.']);
        $this->actingAs($this->accountant)->put(route('accounting.accounts.update', $travel), ['code' => '6500', 'name' => 'Travel', 'type' => 'expense', 'parent_id' => $travel->id])
            ->assertSessionHasErrors(['parent_id' => 'An account cannot be its own parent.']);
    }
}
