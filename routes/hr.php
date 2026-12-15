<?php

use App\Http\Controllers\HumanResources\JobPositionController;
use App\Http\Controllers\HumanResources\OrganizationController;
use App\Http\Controllers\HumanResources\OverviewController;
use Illuminate\Support\Facades\Route;

Route::prefix('hr')->name('hr.')->group(function (): void {
    Route::get('overview', OverviewController::class)->middleware('can:hr.overview.view')->name('overview');

    Route::controller(OrganizationController::class)->group(function (): void {
        Route::get('worksites', 'worksites')->middleware('can:hr.worksites.view')->name('worksites.index');
        Route::get('departments', 'departments')->middleware('can:hr.departments.view')->name('departments.index');

        Route::middleware('can:hr.worksites.manage')->group(function (): void {
            Route::post('worksites', 'storeWorksite')->name('worksites.store');
            Route::patch('worksites/{worksite}', 'updateWorksite')->name('worksites.update');
            Route::patch('worksites/{worksite}/deactivate', 'deactivateWorksite')->name('worksites.deactivate');
        });

        Route::middleware('can:hr.departments.manage')->group(function (): void {
            Route::post('departments', 'storeDepartment')->name('departments.store');
            Route::patch('departments/{department}', 'updateDepartment')->name('departments.update');
            Route::patch('departments/{department}/deactivate', 'deactivateDepartment')->name('departments.deactivate');
        });
    });

    Route::controller(JobPositionController::class)->name('positions.')->group(function (): void {
        Route::get('positions', 'index')->middleware('can:hr.positions.view')->name('index');

        Route::middleware('can:hr.positions.manage')->group(function (): void {
            Route::post('positions', 'store')->name('store');
            Route::patch('positions/{position}', 'update')->name('update');
            Route::patch('positions/{position}/deactivate', 'deactivate')->name('deactivate');
        });
    });
});
