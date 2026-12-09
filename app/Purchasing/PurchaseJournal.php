<?php

namespace App\Purchasing;

use App\Accounting\BooksLock;
use App\Inventory\Enums\JournalStatus;
use App\Models\Company;
use App\Models\PurchaseJournalEntry;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes Purchasing journal lines. Amounts are decimal strings; zero amounts are skipped, negative amounts
 * swap debit and credit so callers can pass signed differences.
 */
class PurchaseJournal
{
    public function record(Model $source, string $date, string $debit, string $credit, string $amount, string $memo): ?PurchaseJournalEntry
    {
        $value = BigDecimal::of($amount)->toScale(4, RoundingMode::HalfUp);

        if ($value->isZero()) {
            return null;
        }

        app(BooksLock::class)->assertOpen(CarbonImmutable::parse($date), 'journals');

        if ($value->isNegative()) {
            [$debit, $credit] = [$credit, $debit];
            $value = $value->negated();
        }

        $entry = new PurchaseJournalEntry([
            'entry_date' => $date,
            'debit_account' => $debit,
            'credit_account' => $credit,
            'amount' => (string) $value,
            'memo' => $memo,
            'status' => JournalStatus::Pending,
            'created_by' => auth()->id(),
        ]);
        $entry->company_id = Company::current()->id;
        $entry->source()->associate($source);
        $entry->save();

        return $entry;
    }
}
