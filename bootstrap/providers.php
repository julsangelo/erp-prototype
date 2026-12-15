<?php

use App\Providers\AccountingServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\InventoryServiceProvider;
use App\Providers\PurchasingServiceProvider;

return [
    AppServiceProvider::class,
    InventoryServiceProvider::class,
    PurchasingServiceProvider::class,
    AccountingServiceProvider::class,
];
