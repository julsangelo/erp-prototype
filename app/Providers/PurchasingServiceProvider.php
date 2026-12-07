<?php

namespace App\Providers;

use App\Inventory\Planning\SupplySource;
use App\Models\StockDocument;
use App\Purchasing\PurchaseOrderSupplySource;
use App\Purchasing\StockDocumentObserver;
use Illuminate\Support\ServiceProvider;

/**
 * Purchasing's hooks into Inventory: open purchase supply for planning, and received qty on purchase
 * orders when goods receipts are posted or reversed.
 */
class PurchasingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PurchaseOrderSupplySource::class], SupplySource::TAG);
    }

    public function boot(): void
    {
        StockDocument::observe(StockDocumentObserver::class);
    }
}
