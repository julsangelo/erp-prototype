<?php

use App\Http\Controllers\HumanResources\SetupController;
use Illuminate\Support\Facades\Route;

Route::get('hr/setup', SetupController::class)->middleware('can:hr.overview.view')->name('hr.setup');
