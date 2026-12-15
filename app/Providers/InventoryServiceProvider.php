<?php

namespace App\Providers;

use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Listeners\QueueBackdatedRecost;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class InventoryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(StockDocumentPosted::class, [QueueBackdatedRecost::class, 'posted']);
    }
}
