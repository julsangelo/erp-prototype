<?php

namespace App\Providers;

use App\Accounting\AccountingJournal;
use App\Accounting\BooksLock;
use App\Accounting\ChartResolver;
use App\Accounting\LegacyAccountSync;
use App\Models\AccountingJournalEntry;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\ItemCategory;
use App\Models\ManualJournal;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * Chart of accounts: one resolver per request, legacy account sources kept in step with the mapping, and journal
 * lines linked to their accounts as they are written.
 */
class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(ChartResolver::class);
    }

    public function boot(): void
    {
        ItemCategory::saved(fn (ItemCategory $category) => app(LegacyAccountSync::class)->category($category));
        ReasonCode::saved(fn (ReasonCode $reason) => app(LegacyAccountSync::class)->reason($reason));
        InventorySetting::saved(fn (InventorySetting $settings) => app(LegacyAccountSync::class)->settings($settings));
        PurchasingSetting::saved(fn (PurchasingSetting $settings) => app(LegacyAccountSync::class)->settings($settings));
        InventoryJournalEntry::creating(fn (InventoryJournalEntry $entry) => LegacyAccountSync::linkJournal($entry));
        PurchaseJournalEntry::creating(fn (PurchaseJournalEntry $entry) => LegacyAccountSync::linkJournal($entry));

        // The books-closed lock on every journal line, whatever path writes it.
        $lock = fn (Model $entry) => app(BooksLock::class)->assertOpen(CarbonImmutable::parse((string) $entry->getAttribute('entry_date')), 'journals');
        InventoryJournalEntry::creating($lock);
        PurchaseJournalEntry::creating($lock);
        AccountingJournalEntry::creating($lock);

        AccountingJournal::registerSource(
            ManualJournal::SOURCE_TYPE,
            'Manual journal',
            fn (int $id): string => route('accounting.opening-balances.index', ['journal' => $id]),
            fn (array $ids): array => ManualJournal::query()->whereKey($ids)->pluck('number', 'id')->map(fn ($number): string => (string) $number)->all(),
            'Manual',
        );
    }
}
