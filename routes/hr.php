<?php

use App\Http\Controllers\HumanResources\EmployeeController;
use App\Http\Controllers\HumanResources\EmploymentClassificationController;
use App\Http\Controllers\HumanResources\JobPositionController;
use App\Http\Controllers\HumanResources\OrganizationController;
use App\Http\Controllers\HumanResources\OverviewController;
use App\Http\Controllers\HumanResources\PayrollGroupController;
use Illuminate\Support\Facades\Route;

Route::prefix('hr')->name('hr.')->group(function (): void {
    Route::get('overview', OverviewController::class)->middleware('can:hr.overview.view')->name('overview');

    Route::controller(EmployeeController::class)->prefix('employees')->name('employees.')->group(function (): void {
        Route::get('/', 'index')->middleware('can:hr.employees.view')->name('index');

        Route::middleware('can:hr.employees.manage')->group(function (): void {
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{employeeRecord}/edit', 'edit')->name('edit');
            Route::patch('{employeeRecord}', 'update')->name('update');
            Route::patch('{employeeRecord}/activate', 'activate')->name('activate');
            Route::patch('{employeeRecord}/deactivate', 'deactivate')->name('deactivate');
        });

        Route::get('{employeeRecord}', 'show')->middleware('can:hr.employees.view')->name('show');
    });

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

    Route::controller(EmploymentClassificationController::class)
        ->middleware('can:hr.settings.manage')->prefix('employment-classifications')->name('employment-classifications.')
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('{classification}', 'update')->name('update');
        });

    Route::controller(PayrollGroupController::class)
        ->middleware('can:hr.payroll.settings.manage')->prefix('payroll-groups')->name('payroll-groups.')
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{payrollGroup}', 'show')->name('show');
            Route::patch('{payrollGroup}', 'update')->name('update');
            Route::post('{payrollGroup}/periods', 'storePeriod')->name('periods.store');
            Route::patch('{payrollGroup}/periods/{period}', 'updatePeriod')->name('periods.update');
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
