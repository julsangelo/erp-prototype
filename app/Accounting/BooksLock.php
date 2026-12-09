<?php

namespace App\Accounting;

use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\User;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * "Books closed up to" (Settings › Accounting settings): nothing posts on or before that date, whatever the
 * user's permissions (inventory.backdate only lifts the stock freeze). Every journal writer checks it: inventory
 * PostingService (with the stock freeze), purchase journals, manufacturing, AccountingJournal::record() and Post
 * to GL; the journal models also check it as they are created, so no path can slip past.
 *
 * Closing the books also moves Inventory's "Stock frozen up to" to at least the same date. Reopening (an earlier
 * date or none, accounting.settings.manage) leaves the stock freeze where it is.
 */
class BooksLock
{
    /** The last closed day of the current company, or null when the books were never closed. Reads without creating. */
    public function closedUntil(): ?CarbonImmutable
    {
        $value = DB::table('accounting_settings')->where('company_id', Company::current()->id)->value('books_closed_until');

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value)->startOfDay() : null;
    }

    /** True when the date is on or before the books-closed date. */
    public function isClosed(CarbonInterface $date): bool
    {
        $until = $this->closedUntil();

        return $until !== null && $date->toDateString() <= $until->toDateString();
    }

    /** The first day that can still be posted, or null when the books were never closed. */
    public function firstOpenDate(): ?CarbonImmutable
    {
        return $this->closedUntil()?->addDay();
    }

    /** Throws "The books are closed up to <d M Y>. Post in an open period." for a closed date. */
    public function assertOpen(CarbonInterface $date, string $field = 'posting_date'): void
    {
        $until = $this->closedUntil();

        if ($until !== null && $date->toDateString() <= $until->toDateString()) {
            throw AccountingException::booksClosed($until, $field);
        }
    }

    /**
     * Sets "Books closed up to" (null reopens every period). Moving it forward also moves the stock freeze to at
     * least the same date. Returns true when the stock freeze moved.
     */
    public function closeUntil(?CarbonInterface $date, ?User $by = null): bool
    {
        return DB::transaction(function () use ($date, $by): bool {
            $company = Company::current();
            $settings = AccountingSetting::query()->whereKey(AccountingSetting::forCompany($company->id)->id)->lockForUpdate()->firstOrFail();
            $before = $settings->books_closed_until?->toDateString();
            $after = $date?->toDateString();

            if ($before === $after) {
                return false;
            }

            $settings->books_closed_until = $date === null ? null : CarbonImmutable::parse($after);
            $settings->updated_by = $by->id ?? $settings->updated_by;
            $settings->save();
            $reopened = $after === null || ($before !== null && $after < $before);
            $label = $date === null ? '' : $date->format('d M Y');

            ActivityLogger::record(
                'accounting.books.closed',
                $settings,
                match (true) {
                    $date === null => 'Reopened every period (books closed up to cleared).',
                    $reopened => "Reopened the books after {$label}.",
                    default => "Closed the books up to {$label}.",
                },
                ['before' => $before, 'after' => $after],
            );

            if ($date === null || $reopened) {
                return false;
            }

            $inventory = InventorySetting::current();
            $frozen = $inventory->stock_frozen_until?->toDateString();

            if ($frozen !== null && $frozen >= $after) {
                return false;
            }

            $inventory->stock_frozen_until = CarbonImmutable::parse($after);
            $inventory->save();
            ActivityLogger::record('inventory.settings.updated', $inventory, "Stock frozen up to moved to {$label} because the books were closed.", [
                'before' => $frozen,
                'after' => $after,
            ]);

            return true;
        }, attempts: 3);
    }
}
