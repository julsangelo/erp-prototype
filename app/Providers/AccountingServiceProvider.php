<?php

namespace App\Providers;

use App\Accounting\ChartResolver;
use App\Accounting\LegacyAccountSync;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\ItemCategory;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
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
    }
}
