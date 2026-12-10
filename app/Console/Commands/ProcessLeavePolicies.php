<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use App\Support\LeaveBalance;
use App\Support\ShiftPattern;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ProcessLeavePolicies extends Command
{
    protected $signature = 'hr:process-leave-policies';

    protected $description = 'Post due leave accruals, carryover, and expiry for the current company';

    public function handle(LeaveBalance $balance): int
    {
        $company = Company::current();
        $today = now(ShiftPattern::DefaultTimezone)->toDateString();
        $failed = false;

        foreach (LeaveType::query()->where('company_id', $company->id)->lazyById() as $type) {
            $history = LeaveBalanceEntry::query()->where('company_id', $company->id)
                ->where('leave_type_id', $type->id)->select('employee_id');
            $automated = $type->is_active && $type->isPaid()
                && ($type->accrual_frequency !== 'none' || $type->carryover_month !== null);

            $employees = Employee::query()->where('company_id', $company->id)
                ->where(function ($query) use ($history, $automated): void {
                    $query->whereIn('id', $history);
                    if ($automated) {
                        $query->orWhere('status', Employee::ACTIVE);
                    }
                });

            foreach ($employees->lazyById() as $employee) {
                try {
                    $balance->process($employee, $type, $today);
                } catch (ValidationException $exception) {
                    $this->error("Leave type {$type->code}: ".$exception->getMessage());
                    $failed = true;
                    break;
                }
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
