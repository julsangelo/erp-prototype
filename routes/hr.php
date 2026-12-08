<?php

use App\Http\Controllers\HumanResources\OrganizationController;
use App\Http\Controllers\HumanResources\SetupController;
use Illuminate\Support\Facades\Route;

Route::get('hr/setup', SetupController::class)->middleware('can:hr.overview.view')->name('hr.setup');

Route::prefix('hr')->name('hr.')->controller(OrganizationController::class)->group(function (): void {
    Route::get('worksites', 'worksites')->middleware('can:hr.organization.view')->name('worksites.index');
    Route::get('departments', 'departments')->middleware('can:hr.organization.view')->name('departments.index');

    Route::middleware('can:hr.organization.manage')->group(function (): void {
        Route::post('worksites', 'storeWorksite')->name('worksites.store');
        Route::patch('worksites/{worksite}', 'updateWorksite')->name('worksites.update');
        Route::patch('worksites/{worksite}/deactivate', 'deactivateWorksite')->name('worksites.deactivate');
        Route::post('departments', 'storeDepartment')->name('departments.store');
        Route::patch('departments/{department}', 'updateDepartment')->name('departments.update');
        Route::patch('departments/{department}/deactivate', 'deactivateDepartment')->name('departments.deactivate');
    });
});
