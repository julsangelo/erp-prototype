<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountStatus;
use App\Inventory\Enums\JournalStatus;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingPostingRequest;
use App\Models\BankAccount;
use App\Models\GlAccount;
use App\Models\ItemCategory;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The posting API of the accounting modules (payables, assets, recost, sales, manual and opening journals).
 * Writes accounting_journal_entries: one row per entry, one debit account, one credit account, one amount.
 *
 * Each entry: ['debit' => side, 'credit' => side, 'amount' => '0.0000', 'memo' => '…', 'scope' => [...]], where a side is
 * - a role key ('ap', 'cash_on_hand', …), resolved through ChartResolver with the optional scope
 *   ['item_category' => ItemCategory|int, 'reason_code_id' => int, 'warehouse_id' => int];
 * - an account code ('6300');
 * - a GlAccount;
 * - a BankAccount, or ['bank_account_id' => int]: its Cash in bank sub-account.
 *
 * Rules: amounts must be greater than zero (scale 4, half up); debit and credit must differ; header and archived
 * accounts are refused (needs-review accounts are written and wait at Post to GL); the books-closed lock applies to
 * the date; the idempotency key (unique per company) makes a repeat return the first call's entries.
 *
 * Entries arrive from many modules, so their shape is checked here at runtime rather than trusted.
 */
class AccountingJournal
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly BooksLock $books,
    ) {}

    /**
     * Registers how a source type drills down (call it from the module's service provider).
     *
     * @param  callable(int): ?string  $urlResolver
     * @param  (callable(list<int>): array<int, string>)|null  $numberResolver
     */
    public static function registerSource(string $type, string $label, callable $urlResolver, ?callable $numberResolver = null, string $group = 'Accounting'): void
    {
        AccountingSources::register($type, $label, $urlResolver, $numberResolver, $group);
    }

    /**
     * Records the entries of one source document.
     *
     * @param  list<array<string, mixed>>  $entries  ['debit' => side, 'credit' => side, 'amount' => '0.0000', 'memo' => ?string, 'scope' => ?array]
     * @return Collection<int, AccountingJournalEntry>
     */
    public function record(string $sourceType, int $sourceId, CarbonInterface $date, array $entries, string $idempotencyKey, ?User $by = null): Collection
    {
        $key = trim($idempotencyKey);
        $sourceType = trim($sourceType);

        if ($key === '') {
            throw new AccountingException('The posting has no idempotency key.', 'idempotency_key');
        }

        if ($sourceType === '' || mb_strlen($sourceType) > 100 || mb_strlen($key) > 150) {
            throw new InvalidArgumentException('The source type must be 1–100 characters and the idempotency key at most 150.');
        }

        try {
            return DB::transaction(function () use ($sourceType, $sourceId, $date, $entries, $key, $by): Collection {
                if (($replay = $this->replay($key, $sourceType, $sourceId)) !== null) {
                    return $replay;
                }

                $this->books->assertOpen($date, 'journals');
                $rows = $this->prepare($entries);
                $companyId = $this->chart->companyId();
                $request = AccountingPostingRequest::query()->create([
                    'company_id' => $companyId,
                    'idempotency_key' => $key,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'user_id' => $by?->id,
                ]);
                $created = new Collection;

                foreach ($rows as $row) {
                    $entry = new AccountingJournalEntry([
                        'source_type' => $sourceType,
                        'source_id' => $sourceId,
                        'posting_request_id' => $request->id,
                        'entry_date' => $date->toDateString(),
                        'debit_account' => $row['debit']->code,
                        'credit_account' => $row['credit']->code,
                        'debit_account_id' => $row['debit']->id,
                        'credit_account_id' => $row['credit']->id,
                        'amount' => (string) $row['amount'],
                        'memo' => $row['memo'],
                        'status' => JournalStatus::Pending,
                        'created_by' => $by->id ?? auth()->id(),
                    ]);
                    $entry->company_id = $companyId;
                    $entry->save();
                    $created->push($entry);
                }

                return $created;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent call with the same key won the insert; return what it wrote.
            return $this->replay($key, $sourceType, $sourceId) ?? throw $exception;
        }
    }

    /**
     * The account a side names (role, code, GlAccount, BankAccount or ['bank_account_id' => id]).
     *
     * @param  mixed  $side  role key, account code, GlAccount, BankAccount or ['bank_account_id' => int]
     * @param  array<array-key, mixed>  $scope  ['item_category' => ItemCategory|int, 'reason_code_id' => int, 'warehouse_id' => int]
     */
    public function resolveSide(mixed $side, array $scope = []): GlAccount
    {
        $companyId = $this->chart->companyId();

        if (is_array($side) && is_numeric($side['bank_account_id'] ?? null)) {
            $side = BankAccount::query()->where('company_id', $companyId)->find((int) $side['bank_account_id'])
                ?? throw new AccountingException('The bank account does not exist.', 'journals');
        }

        if ($side instanceof BankAccount) {
            if ($side->company_id !== $companyId) {
                throw new InvalidArgumentException('The bank account belongs to another company.');
            }

            if (! $side->isActive()) {
                throw new AccountingException("Bank account {$side->code} is archived. Use an active bank account.", 'journals');
            }

            $side = $side->account()->firstOrFail();
        }

        if ($side instanceof GlAccount) {
            if ($side->company_id !== $companyId) {
                throw new InvalidArgumentException('The account belongs to another company.');
            }

            return $side;
        }

        if (! is_string($side) || trim($side) === '') {
            throw new InvalidArgumentException('A journal side must be a role, an account code, a GlAccount or a bank account.');
        }

        $side = trim($side);

        if (preg_match(GlAccount::CODE_PATTERN, $side) === 1) {
            return $this->chart->accountByCode($side)
                ?? throw new AccountingException("Account {$side} is not in the chart of accounts. Add it in Accounting > Chart of accounts.", 'journals');
        }

        $category = $scope['item_category'] ?? null;

        if (is_int($category)) {
            $category = ItemCategory::query()->find($category);
        }

        return $this->chart->resolve(
            $side,
            $category instanceof ItemCategory ? $category : null,
            is_numeric($scope['reason_code_id'] ?? null) ? (int) $scope['reason_code_id'] : null,
            is_numeric($scope['warehouse_id'] ?? null) ? (int) $scope['warehouse_id'] : null,
        )->account;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array{debit: GlAccount, credit: GlAccount, amount: BigDecimal, memo: string|null}>
     */
    private function prepare(array $entries): array
    {
        if ($entries === []) {
            throw new AccountingException('There is nothing to post: add at least one journal entry.', 'journals');
        }

        $rows = [];

        foreach ($entries as $entry) {
            $scope = is_array($entry['scope'] ?? null) ? $entry['scope'] : [];
            $debit = $this->resolveSide($entry['debit'] ?? null, $scope);
            $credit = $this->resolveSide($entry['credit'] ?? null, $scope);
            $amount = $this->amount($entry['amount'] ?? null);

            foreach ([$debit, $credit] as $account) {
                if ($account->is_header || $account->status === AccountStatus::Archived) {
                    throw AccountingException::notReady($account->code);
                }
            }

            if ($debit->id === $credit->id) {
                throw new AccountingException("Debit and credit are the same account ({$debit->code}). Use two different accounts.", 'journals');
            }

            $memo = isset($entry['memo']) && is_string($entry['memo']) && trim($entry['memo']) !== '' ? mb_substr(trim($entry['memo']), 0, 250) : null;
            $rows[] = ['debit' => $debit, 'credit' => $credit, 'amount' => $amount, 'memo' => $memo];
        }

        return $rows;
    }

    private function amount(mixed $value): BigDecimal
    {
        try {
            $amount = $value instanceof BigDecimal ? $value : BigDecimal::of(is_int($value) ? $value : (is_string($value) ? trim($value) : ''));
        } catch (MathException) {
            throw new AccountingException('Journal amounts must be numbers greater than zero.', 'journals');
        }

        $amount = $amount->toScale(4, RoundingMode::HalfUp);

        if (! $amount->isPositive()) {
            throw new AccountingException('Journal amounts must be greater than zero.', 'journals');
        }

        return $amount;
    }

    /** @return Collection<int, AccountingJournalEntry>|null */
    private function replay(string $key, string $sourceType, int $sourceId): ?Collection
    {
        $request = AccountingPostingRequest::query()
            ->where('company_id', $this->chart->companyId())
            ->where('idempotency_key', $key)
            ->first();

        if ($request === null) {
            return null;
        }

        if ($request->source_type !== $sourceType || $request->source_id !== $sourceId) {
            throw new AccountingException('This posting key was already used for another document. Reload the page and try again.', 'idempotency_key');
        }

        return $request->entries()->orderBy('id')->get();
    }
}
