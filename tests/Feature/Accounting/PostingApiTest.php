<?php

namespace Tests\Feature\Accounting;

use App\Accounting\AccountingException;
use App\Accounting\AccountingJournal;
use App\Accounting\AccountingSources;
use App\Accounting\AccountRoles;
use App\Accounting\BooksLock;
use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\BankAccountStatus;
use App\Accounting\Enums\MappingScope;
use App\Inventory\Enums\JournalStatus;
use App\Models\AccountingJournalEntry;
use App\Models\AccountRoleMapping;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Feature\Inventory\InventoryTestHelpers;
use Tests\TestCase;

class PostingApiTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private AccountingJournal $journal;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
        $this->journal = app(AccountingJournal::class);
        $this->accountant = User::factory()->withRole('accountant')->create();
    }

    private function account(string $code): GlAccount
    {
        return GlAccount::query()->where('company_id', Company::current()->id)->where('code', $code)->firstOrFail();
    }

    private function bank(string $code = 'BDO-CA', string $glCode = '1011'): BankAccount
    {
        $header = $this->account('1010');
        $gl = GlAccount::query()->firstOrCreate(
            ['company_id' => Company::current()->id, 'code' => $glCode],
            ['name' => 'BDO current', 'type' => AccountType::Asset, 'normal_balance' => AccountType::Asset->normalBalance(), 'parent_id' => $header->id, 'is_header' => false, 'is_control' => false, 'status' => AccountStatus::Active],
        );

        return BankAccount::query()->create([
            'company_id' => Company::current()->id,
            'code' => $code,
            'name' => 'BDO current',
            'bank_name' => 'BDO Unibank',
            'account_number' => '0012-3456-1234',
            'currency' => 'PHP',
            'gl_account_id' => $gl->id,
            'status' => BankAccountStatus::Active,
        ]);
    }

    public function test_record_resolves_roles_codes_accounts_and_bank_accounts(): void
    {
        $bank = $this->bank();
        $entries = $this->journal->record('payment_voucher', 7, CarbonImmutable::today(), [
            ['debit' => 'ap', 'credit' => $bank, 'amount' => '1000.00', 'memo' => 'Pay supplier'],
            ['debit' => '6300', 'credit' => ['bank_account_id' => $bank->id], 'amount' => '15'],
            ['debit' => $this->account('1430'), 'credit' => 'cash_on_hand', 'amount' => '200.125'],
        ], 'pv-7-post', $this->accountant);

        $this->assertCount(3, $entries);
        $this->assertSame(['2100', '1011', '1000.0000', 'Pay supplier'], [$entries[0]->debit_account, $entries[0]->credit_account, $entries[0]->amount, $entries[0]->memo]);
        $this->assertSame($bank->gl_account_id, $entries[1]->credit_account_id);
        $this->assertSame('6300', $entries[1]->debit_account);
        $this->assertSame(['1430', '1000', '200.1250'], [$entries[2]->debit_account, $entries[2]->credit_account, $entries[2]->amount]);
        $this->assertSame($this->account('1000')->id, $entries[2]->credit_account_id);

        $stored = AccountingJournalEntry::query()->orderBy('id')->get();
        $this->assertCount(3, $stored);
        $this->assertTrue($stored->every(fn (AccountingJournalEntry $entry): bool => $entry->status === JournalStatus::Pending
            && $entry->source_type === 'payment_voucher' && $entry->source_id === 7 && $entry->created_by === $this->accountant->id));
    }

    public function test_record_resolves_a_role_through_the_scope(): void
    {
        $category = ItemCategory::query()->create(['company_id' => Company::current()->id, 'name' => 'Spares', 'code' => 'SP']);
        $override = GlAccount::query()->create([
            'company_id' => Company::current()->id, 'code' => '1151', 'name' => 'Inventory – spares', 'type' => AccountType::Asset,
            'normal_balance' => AccountType::Asset->normalBalance(), 'is_header' => false, 'is_control' => true, 'status' => AccountStatus::Active,
        ]);
        AccountRoleMapping::query()->create(['company_id' => Company::current()->id, 'role' => 'inventory', 'scope_type' => MappingScope::ItemCategory, 'scope_id' => $category->id, 'gl_account_id' => $override->id]);

        $entries = $this->journal->record('recost', 3, CarbonImmutable::today(), [
            ['debit' => 'inventory', 'credit' => 'ppv', 'amount' => '5', 'scope' => ['item_category' => $category]],
            ['debit' => 'inventory', 'credit' => 'ppv', 'amount' => '5', 'scope' => ['item_category' => $category->id]],
            ['debit' => 'inventory', 'credit' => 'ppv', 'amount' => '5'],
        ], 'recost-3');

        $this->assertSame(['1151', '1151', '1150'], $entries->pluck('debit_account')->all());
        $this->assertSame('5180', $entries[0]->credit_account);
    }

    public function test_cash_on_hand_and_the_payables_roles_have_their_defaults(): void
    {
        foreach (['cash_on_hand' => '1000', 'fx_gain' => '4120', 'fx_loss' => '6120', 'bank_charges' => '6300', 'supplier_advances' => '1430', 'ppv' => '5180'] as $role => $code) {
            $this->assertSame($code, AccountRoles::get($role)->defaultCode);
            $this->assertSame($code, $this->journal->resolveSide($role)->code, $role);
        }
    }

    public function test_record_is_idempotent_on_the_key(): void
    {
        $first = $this->journal->record('payment_voucher', 9, CarbonImmutable::today(), [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => '10']], 'pv-9');
        $again = $this->journal->record('payment_voucher', 9, CarbonImmutable::today(), [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => '10']], 'pv-9');

        $this->assertSame($first->modelKeys(), $again->modelKeys());
        $this->assertSame(1, AccountingJournalEntry::query()->count());

        try {
            $this->journal->record('payment_voucher', 10, CarbonImmutable::today(), [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => '10']], 'pv-9');
            $this->fail('A key reused for another document must be refused.');
        } catch (AccountingException $exception) {
            $this->assertSame('idempotency_key', $exception->field());
        }

        $this->expectException(AccountingException::class);
        $this->journal->record('payment_voucher', 11, CarbonImmutable::today(), [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => '10']], '  ');
    }

    public function test_record_refuses_amounts_of_zero_or_less(): void
    {
        foreach (['0', '-5', '0.00001', 'abc'] as $amount) {
            try {
                $this->journal->record('payment_voucher', 1, CarbonImmutable::today(), [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => $amount]], "pv-{$amount}");
                $this->fail("Amount {$amount} must be refused.");
            } catch (AccountingException $exception) {
                $this->assertStringContainsString('greater than zero', $exception->getMessage());
            }
        }

        $this->assertSame(0, AccountingJournalEntry::query()->count());
    }

    public function test_record_refuses_headers_archived_accounts_unknown_codes_and_same_sides(): void
    {
        $cases = [
            [['debit' => '1010', 'credit' => 'ap', 'amount' => '1'], 'Account 1010 is not ready for posting'],
            [['debit' => '9876', 'credit' => 'ap', 'amount' => '1'], 'Account 9876 is not in the chart of accounts'],
            [['debit' => 'ap', 'credit' => 'ap', 'amount' => '1'], 'Debit and credit are the same account (2100)'],
        ];
        $this->account('6050')->forceFill(['status' => AccountStatus::Archived])->save();
        $cases[] = [['debit' => '6050', 'credit' => 'ap', 'amount' => '1'], 'Account 6050 is not ready for posting'];
        $archived = $this->bank('OLD', '1013');
        $archived->forceFill(['status' => BankAccountStatus::Archived])->save();
        $cases[] = [['debit' => 'ap', 'credit' => $archived, 'amount' => '1'], 'Bank account OLD is archived'];

        foreach ($cases as $index => [$entry, $message]) {
            try {
                $this->journal->record('payment_voucher', 1, CarbonImmutable::today(), [$entry], "case-{$index}");
                $this->fail("Case {$index} must be refused.");
            } catch (AccountingException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }

        $this->assertSame(0, AccountingJournalEntry::query()->count());
    }

    public function test_record_respects_the_books_closed_lock(): void
    {
        $closed = CarbonImmutable::today()->subDays(9);
        $this->closeBooks($closed->toDateString());

        try {
            $this->journal->record('payment_voucher', 1, $closed, [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => '1']], 'pv-closed');
            $this->fail('A closed date must be refused.');
        } catch (AccountingException $exception) {
            $this->assertSame("The books are closed up to {$closed->format('d M Y')}. Post in an open period.", $exception->getMessage());
        }

        $entries = $this->journal->record('payment_voucher', 1, $closed->addDay(), [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => '1']], 'pv-open');
        $this->assertCount(1, $entries);
    }

    public function test_registered_sources_give_a_label_and_a_link(): void
    {
        AccountingJournal::registerSource('payment_voucher', 'Payment voucher', fn (int $id): string => "/payables/vouchers/{$id}", fn (array $ids): array => array_combine($ids, array_map(fn (int $id): string => sprintf('PV-2026-%04d', $id), $ids)), 'Payables');

        try {
            $described = AccountingSources::describe([['payment_voucher', 4], ['unknown_type', 2]]);
            $this->assertSame(['label' => 'PV-2026-0004', 'href' => '/payables/vouchers/4'], $described['payment_voucher#4']);
            $this->assertSame(['label' => 'unknown_type #2', 'href' => null], $described['unknown_type#2']);
            $this->assertContains('Payables', AccountingSources::groups());
        } finally {
            AccountingSources::forget('payment_voucher');
        }
    }

    public function test_the_entries_are_append_only(): void
    {
        $entry = $this->journal->record('payment_voucher', 1, CarbonImmutable::today(), [['debit' => 'ap', 'credit' => 'cash_on_hand', 'amount' => '1']], 'pv-1')->first();
        $this->assertInstanceOf(AccountingJournalEntry::class, $entry);

        $this->expectException(\LogicException::class);
        $entry->forceFill(['amount' => '2'])->save();
    }

    public function test_an_item_source_is_not_required_for_scope(): void
    {
        // Free-string source types work without registration.
        $item = Item::factory()->create();
        $entries = $this->journal->record('asset_card', $item->id, CarbonImmutable::today(), [['debit' => '1510', 'credit' => 'asset_clearing', 'amount' => '100']], 'ast-1');
        $this->assertSame('asset_card', $entries->first()?->source_type);
    }

    private function closeBooks(string $date): void
    {
        app(BooksLock::class)->closeUntil(CarbonImmutable::parse($date), $this->accountant);
    }
}
