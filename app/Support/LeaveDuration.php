<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Validation\ValidationException;

final readonly class LeaveDuration
{
    public function __construct(private ScheduleResolver $schedules) {}

    /**
     * Count half-day units over an inclusive range. Any dates in $halfDays
     * must be scheduled working days within the range.
     *
     * @param  list<string>  $halfDays
     */
    public function workingUnits(Employee $employee, string $from, string $through, array $halfDays = []): int
    {
        $start = ShiftPattern::workDate($from);
        $end = ShiftPattern::workDate($through);
        if ($end < $start) {
            throw ValidationException::withMessages(['through' => 'The last leave date must be on or after the first.']);
        }

        $partial = array_fill_keys($halfDays, true);
        $units = 0;
        for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $schedule = $this->schedules->forWorkDate($employee, $date);
            if ($schedule === null) {
                throw ValidationException::withMessages(['schedule' => "No work schedule is assigned for {$date}."]);
            }
            if ($schedule['day_type'] === 'working_day') {
                $units += isset($partial[$date]) ? 1 : 2;
                unset($partial[$date]);
            }
        }
        if ($partial !== []) {
            throw ValidationException::withMessages(['half_days' => 'Half-day dates must be working days within the leave dates.']);
        }
        if ($units === 0) {
            throw ValidationException::withMessages(['through' => 'The leave dates must include a working day.']);
        }

        return $units;
    }
}
