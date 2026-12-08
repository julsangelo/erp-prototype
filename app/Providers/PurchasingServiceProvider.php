<?php

namespace App\Providers;

use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Events\StockDocumentReversed;
use App\Inventory\Planning\SupplySource;
use App\Purchasing\Listeners\ReceiptEventListener;
use App\Purchasing\PurchaseOrderSupplySource;
use Illuminate\Support\Facades\Event;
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
        // Listeners live outside app/Listeners, so event discovery does not register them a second time.
        Event::listen(StockDocumentPosted::class, [ReceiptEventListener::class, 'posted']);
        Event::listen(StockDocumentReversed::class, [ReceiptEventListener::class, 'reversed']);
    }
}
