<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\WorkShift;
use App\Support\ActivityLogger;
use App\Support\ShiftPattern;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeScheduleController extends Controller
{
    public function show(Employee $employeeRecord): Response
    {
        abort_unless($employeeRecord->company_id === Company::current()->id, 404);

        return Inertia::render('hr/employee-schedule', [
            'record' => [
                'id' => $employeeRecord->id,
                'number' => $employeeRecord->employee_number,
                'name' => $employeeRecord->display_name ?? $employeeRecord->legal_name,
            ],
            'assignments' => $this->assignments($employeeRecord)
                ->with('workShift:id,name,code,is_active')->orderByDesc('effective_from')->paginate(15)
                ->through(fn (EmployeeScheduleAssignment $assignment): array => [
                    'id' => $assignment->id,
                    'effective_from' => $assignment->effective_from->toDateString(),
                    'effective_until' => $assignment->effective_until?->toDateString(),
                    'shift' => $assignment->workShift->only(['id', 'name', 'code', 'is_active']),
                ]),
            'shifts' => Gate::allows('hr.schedules.manage')
                ? WorkShift::query()->where('company_id', $employeeRecord->company_id)->where('is_active', true)
                    ->orderBy('code')->get(['id', 'name', 'code'])
                : [],
        ]);
    }

    public function store(Request $request, Employee $employeeRecord): RedirectResponse
    {
        abort_unless($employeeRecord->company_id === Company::current()->id, 404);
        $dates = $request->validate([
            'work_shift_id' => ['required', 'integer', 'min:1'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after:effective_from'],
        ]);

        DB::transaction(function () use ($employeeRecord, $dates): void {
            $employee = $this->lockEmployee($employeeRecord);
            $shift = WorkShift::query()->where('company_id', $employee->company_id)->lockForUpdate()->findOrFail((int) $dates['work_shift_id']);
            if (! $shift->is_active) {
                throw ValidationException::withMessages(['work_shift_id' => 'Select an active work shift.']);
            }

            $assignment = new EmployeeScheduleAssignment([
                'effective_from' => $dates['effective_from'], 'effective_until' => $dates['effective_until'] ?? null,
            ]);
            $assignment->employee()->associate($employee);
            $assignment->workShift()->associate($shift);
            $this->ensureNoOverlap($employee, $assignment, 'effective_from');
            $assignment->save();
            ActivityLogger::record('hr.schedule.assignment.created', $employee, 'Work schedule assigned.');
        }, attempts: 3);

        Inertia::flash('message', 'Work schedule assigned.');

        return to_route('hr.employees.schedule.show', $employeeRecord);
    }

    public function update(Request $request, Employee $employeeRecord, int $scheduleAssignment): RedirectResponse
    {
        abort_unless($employeeRecord->company_id === Company::current()->id, 404);
        $this->assignments($employeeRecord)->findOrFail($scheduleAssignment);
        $dates = $request->validate(['effective_until' => ['required', 'date_format:Y-m-d']]);

        DB::transaction(function () use ($employeeRecord, $scheduleAssignment, $dates): void {
            $employee = $this->lockEmployee($employeeRecord);
            $assignment = $this->assignments($employee)->with('workShift')->findOrFail($scheduleAssignment);
            if ($dates['effective_until'] <= $assignment->effective_from->toDateString()) {
                throw ValidationException::withMessages(['effective_until' => 'The first unassigned date must be after the effective date.']);
            }

            $assignment->fill($dates);
            if ($assignment->isDirty()) {
                $this->ensureNoOverlap($employee, $assignment, 'effective_until');
                $assignment->save();
                ActivityLogger::record('hr.schedule.assignment.updated', $employee, 'Work schedule end date saved.');
            }
        }, attempts: 3);

        Inertia::flash('message', 'Work schedule end date saved.');

        return to_route('hr.employees.schedule.show', $employeeRecord);
    }

    private function lockEmployee(Employee $employee): Employee
    {
        // Lock the employee even when there are no assignments yet.
        return Employee::query()->where('company_id', $employee->company_id)->lockForUpdate()->findOrFail($employee->id);
    }

    /** @return Builder<EmployeeScheduleAssignment> */
    private function assignments(Employee $employee): Builder
    {
        return EmployeeScheduleAssignment::query()->where('employee_id', $employee->id)
            ->whereHas('workShift', fn ($query) => $query->where('company_id', $employee->company_id));
    }

    private function ensureNoOverlap(Employee $employee, EmployeeScheduleAssignment $assignment, string $errorField): void
    {
        $from = $assignment->effective_from->toDateString();
        $until = $assignment->effective_until?->toDateString();
        $other = $this->assignments($employee)->when($assignment->exists, fn ($query) => $query->whereKeyNot($assignment->id));

        $dateOverlap = (clone $other)
            ->when($until !== null, fn ($query) => $query->where('effective_from', '<', $until))
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $from))
            ->exists();

        if ($dateOverlap) {
            throw ValidationException::withMessages([$errorField => 'This schedule overlaps an existing assignment.']);
        }

        // Opposite UTC offsets and overnight attribution can make work dates four days apart overlap.
        foreach (array_filter([$from, $until]) as $boundary) {
            $day = ShiftPattern::workDate($boundary);
            $first = $day->modify('-5 days');
            $last = $day->modify('+5 days');
            $nearby = (clone $other)->where('effective_from', '<=', $last->format('Y-m-d'))
                ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $first->format('Y-m-d')))
                ->with('workShift')->get();

            $intervals = $this->boundaryIntervals($assignment, $first, $last);
            foreach ($nearby as $neighbor) {
                foreach ($this->boundaryIntervals($neighbor, $first, $last) as $existing) {
                    foreach ($intervals as $interval) {
                        if ($existing['start'] < $interval['end'] && $interval['start'] < $existing['end']) {
                            throw ValidationException::withMessages([$errorField => 'Planned shift times overlap at the assignment boundary.']);
                        }
                    }
                }
            }
        }
    }

    /** @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}> */
    private function boundaryIntervals(EmployeeScheduleAssignment $assignment, DateTimeImmutable $first, DateTimeImmutable $last): array
    {
        $pattern = $assignment->workShift->pattern();
        $from = ShiftPattern::workDate($assignment->effective_from->toDateString());
        $until = $assignment->effective_until === null ? null : ShiftPattern::workDate($assignment->effective_until->toDateString());
        $intervals = [];
        for ($day = max($first, $from); $day <= $last && ($until === null || $day < $until); $day = $day->modify('+1 day')) {
            $interval = $pattern->interval($day);
            if ($interval !== null) {
                $intervals[] = ['start' => $interval['start'], 'end' => $interval['end']];
            }
        }

        return $intervals;
    }
}
