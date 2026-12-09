<?php

use App\Providers\AccountingServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\PurchasingServiceProvider;

return [
    AppServiceProvider::class,
    PurchasingServiceProvider::class,
    AccountingServiceProvider::class,
];
