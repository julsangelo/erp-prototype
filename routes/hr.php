<?php

use App\Http\Controllers\HumanResources\AttendanceController;
use App\Http\Controllers\HumanResources\EmployeeController;
use App\Http\Controllers\HumanResources\EmployeeDocumentController;
use App\Http\Controllers\HumanResources\EmployeeScheduleController;
use App\Http\Controllers\HumanResources\EmployeeSensitiveRecordController;
use App\Http\Controllers\HumanResources\EmploymentClassificationController;
use App\Http\Controllers\HumanResources\EmploymentHistoryController;
use App\Http\Controllers\HumanResources\HolidayCalendarController;
use App\Http\Controllers\HumanResources\JobPositionController;
use App\Http\Controllers\HumanResources\LeaveBalanceController;
use App\Http\Controllers\HumanResources\LeaveRequestController;
use App\Http\Controllers\HumanResources\LeaveTypeController;
use App\Http\Controllers\HumanResources\OrganizationController;
use App\Http\Controllers\HumanResources\OverviewController;
use App\Http\Controllers\HumanResources\PayrollComponentController;
use App\Http\Controllers\HumanResources\PayrollGroupController;
use App\Http\Controllers\HumanResources\PayrollRunController;
use App\Http\Controllers\HumanResources\PayrollStatutoryRuleController;
use App\Http\Controllers\HumanResources\ReportingLineController;
use App\Http\Controllers\HumanResources\TimekeepingController;
use App\Http\Controllers\HumanResources\WorkScheduleController;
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

        Route::get('{employeeRecord}', 'show')->whereNumber('employeeRecord')
            ->middleware('cache.headers:private;no_store')->name('show');
    });

    Route::get('reporting-lines', [ReportingLineController::class, 'index'])
        ->middleware('can:hr.employees.view')->name('reporting-lines.index');
    Route::get('my-team', [ReportingLineController::class, 'team'])
        ->middleware(['can:hr.employees.team.view', 'cache.headers:private;no_store'])->name('my-team.index');
    Route::get('compensation', [EmploymentHistoryController::class, 'compensationIndex'])
        ->middleware('cache.headers:private;no_store')->name('compensation.index');

    Route::get('timekeeping', [TimekeepingController::class, 'index'])
        ->middleware('cache.headers:private;no_store')->name('timekeeping.index');
    Route::post('timekeeping/{timekeepingDay}/decision', [TimekeepingController::class, 'decide'])
        ->middleware('can:hr.timekeeping.approve')->whereNumber('timekeepingDay')->name('timekeeping.decide');

    Route::controller(AttendanceController::class)->prefix('attendance')->name('attendance.')
        ->middleware('cache.headers:private;no_store')->group(function (): void {
            Route::get('/', 'index')->middleware('can:hr.timekeeping.view')->name('index');
            Route::get('records/{attendancePunch}', 'show')->middleware('can:hr.timekeeping.view')
                ->whereNumber('attendancePunch')->name('show');
            Route::post('records/{attendancePunch}/corrections', 'correct')->middleware('can:hr.timekeeping.manage')
                ->whereNumber('attendancePunch')->name('correct');

            Route::middleware('can:hr.timekeeping.import')->group(function (): void {
                Route::get('imports/create', 'create')->name('create');
                Route::post('imports', 'preview')->name('preview');
                Route::get('imports/{attendanceImport}', 'batch')->whereNumber('attendanceImport')->name('batch');
                Route::post('imports/{attendanceImport}/confirm', 'confirm')->whereNumber('attendanceImport')->name('confirm');
            });
        });

    Route::controller(LeaveTypeController::class)->prefix('leave-types')->name('leave-types.')->group(function (): void {
        Route::get('/', 'index')->middleware('can:hr.leave.view')->name('index');
        Route::get('{leaveType}', 'show')->middleware('can:hr.leave.view')->whereNumber('leaveType')->name('show');
        Route::post('/', 'store')->middleware('can:hr.leave.manage')->name('store');
        Route::patch('{leaveType}', 'update')->middleware('can:hr.leave.manage')->whereNumber('leaveType')->name('update');
    });

    Route::get('leave-balances', [LeaveBalanceController::class, 'index'])
        ->middleware(['can:hr.leave.view', 'cache.headers:private;no_store'])->name('leave-balances.index');

    Route::controller(LeaveRequestController::class)->prefix('leave-requests')->name('leave-requests.')
        ->middleware('cache.headers:private;no_store')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{leaveRequest}', 'show')->whereNumber('leaveRequest')->name('show');
            Route::middleware('can:hr.leave.request')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::patch('{leaveRequest}', 'update')->whereNumber('leaveRequest')->name('update');
                Route::post('{leaveRequest}/submit', 'submit')->whereNumber('leaveRequest')->name('submit');
            });
            Route::post('{leaveRequest}/cancel', 'cancel')->whereNumber('leaveRequest')->name('cancel');
            Route::middleware('can:hr.leave.approve')->group(function (): void {
                Route::post('{leaveRequest}/approve', 'approve')->whereNumber('leaveRequest')->name('approve');
                Route::post('{leaveRequest}/reject', 'reject')->whereNumber('leaveRequest')->name('reject');
            });
            Route::post('{leaveRequest}/reverse', 'reverse')->middleware('can:hr.leave.manage')->whereNumber('leaveRequest')->name('reverse');
        });

    Route::prefix('employees/{employeeRecord}')->name('employees.')
        ->whereNumber('employeeRecord')->middleware('cache.headers:private;no_store')
        ->group(function (): void {
            Route::get('leave-balances', [LeaveBalanceController::class, 'show'])
                ->middleware('can:hr.leave.view')->name('leave-balances.show');
            Route::post('leave-balances', [LeaveBalanceController::class, 'store'])
                ->middleware('can:hr.leave.manage')->name('leave-balances.store');

            Route::controller(EmployeeScheduleController::class)->prefix('schedule')->name('schedule.')->group(function (): void {
                Route::get('/', 'show')->middleware('can:hr.schedules.view')->name('show');
                Route::middleware('can:hr.schedules.manage')->group(function (): void {
                    Route::post('/', 'store')->name('store');
                    Route::patch('{scheduleAssignment}', 'update')->whereNumber('scheduleAssignment')->name('update');
                });
            });

            Route::controller(EmploymentHistoryController::class)->group(function (): void {
                Route::middleware('can:hr.employees.manage')->group(function (): void {
                    Route::get('assignments/create', 'createAssignment')->name('assignments.create');
                    Route::post('assignments', 'storeAssignment')->name('assignments.store');
                });
                Route::get('compensation', 'compensation')->name('compensation.show');
                Route::post('compensation', 'storeCompensation')
                    ->middleware('can:hr.payroll.compensation.manage')->name('compensation.store');
            });

            Route::controller(EmployeeSensitiveRecordController::class)->group(function (): void {
                Route::get('private', 'showPrivate')->name('private.show');
                Route::get('private/reveal', 'revealPrivate')->middleware('can:hr.employees.private.view')->name('private.reveal');
                Route::patch('private', 'updatePrivate')->middleware('can:hr.employees.private.manage')->name('private.update');

                Route::get('payroll-details', 'showPayroll')->name('payroll-details.show');
                Route::get('payroll-details/reveal', 'revealPayroll')->middleware('can:hr.payroll.employee_details.view')->name('payroll-details.reveal');
                Route::patch('payroll-details', 'updatePayroll')->middleware('can:hr.payroll.employee_details.manage')->name('payroll-details.update');
            });

            Route::controller(EmployeeDocumentController::class)->prefix('private/documents')->name('private.documents.')
                ->whereNumber('employeeDocument')->group(function (): void {
                    Route::post('/', 'store')->middleware('can:hr.employees.private.manage')->name('store');
                    Route::patch('{employeeDocument}', 'update')->middleware('can:hr.employees.private.manage')->name('update');
                    Route::get('{employeeDocument}/download', 'download')->middleware('can:hr.employees.private.view')->name('download');
                });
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

    Route::controller(WorkScheduleController::class)->prefix('work-schedules')->name('work-schedules.')->group(function (): void {
        Route::middleware(['can:hr.schedules.view', 'cache.headers:private;no_store'])->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{workShift}', 'show')->whereNumber('workShift')->name('show');
        });
        Route::middleware('can:hr.schedules.manage')->group(function (): void {
            Route::post('/', 'store')->name('store');
            Route::patch('{workShift}', 'update')->whereNumber('workShift')->name('update');
            Route::patch('{workShift}/status', 'status')->whereNumber('workShift')->name('status');
        });
    });

    Route::controller(HolidayCalendarController::class)->prefix('holiday-calendars')->name('holiday-calendars.')->group(function (): void {
        Route::middleware('can:hr.schedules.view')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{holidayCalendarEntry}', 'show')->whereNumber('holidayCalendarEntry')->name('show');
        });
        Route::middleware('can:hr.schedules.manage')->group(function (): void {
            Route::post('/', 'store')->name('store');
            Route::patch('{holidayCalendarEntry}', 'update')->whereNumber('holidayCalendarEntry')->name('update');
        });
    });

    Route::controller(EmploymentClassificationController::class)
        ->middleware('can:hr.settings.manage')->prefix('employment-classifications')->name('employment-classifications.')
        ->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('{classification}', 'update')->name('update');
        });

    Route::controller(PayrollComponentController::class)->prefix('payroll-components')->name('payroll-components.')
        ->middleware(['can:hr.payroll.components.manage', 'cache.headers:private;no_store'])->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{payrollComponent}', 'show')->name('show');
            Route::patch('{payrollComponent}', 'update')->name('update');
        });

    Route::controller(PayrollStatutoryRuleController::class)->prefix('payroll-rules')->name('payroll-rules.')
        ->middleware('cache.headers:private;no_store')->group(function (): void {
            Route::middleware('can:hr.payroll.rules.view')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('{payrollStatutoryRuleVersion}', 'show')->whereNumber('payrollStatutoryRuleVersion')->name('show');
            });
            Route::middleware('can:hr.payroll.rules.manage')->group(function (): void {
                Route::post('/', 'store')->name('store');
                Route::patch('{payrollStatutoryRuleVersion}', 'update')->whereNumber('payrollStatutoryRuleVersion')->name('update');
                Route::patch('{payrollStatutoryRuleVersion}/verify', 'verify')->whereNumber('payrollStatutoryRuleVersion')->name('verify');
                Route::patch('{payrollStatutoryRuleVersion}/retire', 'retire')->whereNumber('payrollStatutoryRuleVersion')->name('retire');
            });
        });

    Route::controller(PayrollRunController::class)->prefix('payroll-runs')->name('payroll-runs.')
        ->middleware('cache.headers:private;no_store')->group(function (): void {
            Route::get('/', 'index')->middleware('can:hr.payroll.runs.view')->name('index');
            Route::get('create', 'create')->middleware('can:hr.payroll.runs.manage')->name('create');
            Route::post('/', 'store')->middleware('can:hr.payroll.runs.manage')->name('store');
            Route::get('{payrollRun}', 'show')->whereNumber('payrollRun')->middleware('can:hr.payroll.runs.view')->name('show');
            Route::patch('{payrollRun}/inputs', 'refreshInputs')->whereNumber('payrollRun')->middleware('can:hr.payroll.runs.manage')->name('refresh-inputs');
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
            Route::get('{payrollGroup}/periods/{period}/cutoff', [TimekeepingController::class, 'cutoff'])->middleware('cache.headers:private;no_store')->name('periods.cutoff');
            Route::post('{payrollGroup}/periods/{period}/prepare', [TimekeepingController::class, 'prepare'])->name('periods.prepare');
            Route::post('{payrollGroup}/periods/{period}/lock', 'lockPeriod')->name('periods.lock');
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
