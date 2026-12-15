<?php

namespace App\Support;

use App\Models\Company;
use App\Models\PayrollGroup;
use Illuminate\Validation\ValidationException;

class PayrollPolicy
{
    public const array PAY_BASES = ['monthly' => 'Monthly', 'daily' => 'Daily', 'hourly' => 'Hourly'];

    public const array FREQUENCIES = ['semi_monthly' => 'Semi-monthly', 'monthly' => 'Monthly', 'weekly' => 'Weekly'];

    public const array PRORATION_METHODS = ['scheduled_days' => 'Scheduled days', 'scheduled_hours' => 'Scheduled hours'];

    public const array HOLIDAY_TREATMENTS = [
        'include_scheduled' => 'Include scheduled holidays in the divisor',
        'exclude_scheduled' => 'Exclude scheduled holidays from the divisor',
    ];

    public const array ROUNDING_MODES = ['half_up' => 'Half up', 'half_even' => 'Half even'];

    public const int MAX_ROUNDING_SCALE = 4;

    public static function isScheduledAmount(mixed $amount): bool
    {
        return is_string($amount)
            && preg_match('/\A[0-9]{1,4}(?:\.[0-9]{1,4})?\z/', $amount) === 1
            && preg_match('/[1-9]/', $amount) === 1;
    }

    public static function isComplete(PayrollGroup $group): bool
    {
        return isset(self::PRORATION_METHODS[$group->proration_method], self::HOLIDAY_TREATMENTS[$group->holiday_treatment], self::ROUNDING_MODES[$group->rounding_mode])
            && self::isScheduledAmount($group->scheduled_days)
            && self::isScheduledAmount($group->scheduled_hours)
            && $group->rounding_scale !== null
            && $group->rounding_scale >= 0
            && $group->rounding_scale <= self::MAX_ROUNDING_SCALE;
    }

    public function requireForCalculation(int $groupId): PayrollGroup
    {
        $group = PayrollGroup::query()->where('company_id', Company::current()->id)->findOrFail($groupId);

        if (! self::isComplete($group)) {
            throw ValidationException::withMessages(['payroll_group_id' => 'Complete the policy for the selected payroll group before calculating payroll.']);
        }

        return $group;
    }
}
