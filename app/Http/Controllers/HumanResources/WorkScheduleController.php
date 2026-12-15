<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveWorkShiftRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\WorkShift;
use App\Support\ActivityLogger;
use App\Support\ShiftPattern;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WorkScheduleController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->render($request, null);
    }

    public function show(Request $request, WorkShift $workShift): Response
    {
        abort_unless($workShift->company_id === Company::current()->id, 404);

        return $this->render($request, $workShift);
    }

    private function render(Request $request, ?WorkShift $shift): Response
    {
        $company = Company::current();
        $search = $request->string('search')->trim()->limit(100, '')->toString();

        return Inertia::render('hr/work-schedules', [
            'shifts' => WorkShift::query()->where('company_id', $company->id)->orderBy('code')
                ->paginate(15, ['id', 'name', 'code', 'timezone', 'starts_at', 'ends_at', 'ends_next_day', 'is_active'])
                ->withQueryString(),
            'shift' => $shift?->only([
                'id', 'name', 'code', 'timezone', 'starts_at', 'ends_at', 'ends_next_day',
                'work_date_attribution', 'holiday_rest_day', 'working_days', 'breaks', 'is_active',
            ]),
            'shiftInUse' => $shift?->scheduleAssignments()->exists() ?? false,
            'holidayRestDayOptions' => ShiftPattern::HolidayRestDayOptions,
            'employeeSearch' => $search,
            'employees' => fn () => Gate::allows('hr.schedules.view')
                ? Employee::query()->where('company_id', $company->id)
                    ->when($search !== '', fn ($query) => $query->whereAny(['employee_number', 'legal_name', 'display_name'], 'like', "%{$search}%"))
                    ->orderBy('legal_name')->orderBy('id')
                    ->paginate(10, ['id', 'employee_number', 'legal_name', 'display_name'], 'employee_page')
                    ->withQueryString()
                : null,
        ]);
    }

    public function store(SaveWorkShiftRequest $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(SaveWorkShiftRequest $request, WorkShift $workShift): RedirectResponse
    {
        return $this->save($request, $workShift);
    }

    public function status(Request $request, WorkShift $workShift): RedirectResponse
    {
        $company = Company::current();
        abort_unless($workShift->company_id === $company->id, 404);
        $request->validate(['is_active' => ['required', 'boolean']]);

        DB::transaction(function () use ($company, $request, $workShift): void {
            $shift = WorkShift::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($workShift->id);
            $shift->is_active = $request->boolean('is_active');
            if ($shift->isDirty()) {
                $shift->save();
                ActivityLogger::record($shift->is_active ? 'hr.schedule.shift.activated' : 'hr.schedule.shift.deactivated', $shift, 'Work shift status changed.');
            }
        }, attempts: 3);

        Inertia::flash('message', 'Work shift status saved.');

        return to_route('hr.work-schedules.show', $workShift);
    }

    private function save(SaveWorkShiftRequest $request, ?WorkShift $shift): RedirectResponse
    {
        $company = Company::current();
        $attributes = $request->shiftAttributes();

        try {
            $record = DB::transaction(function () use ($company, $shift, $attributes): WorkShift {
                $record = $shift === null
                    ? new WorkShift
                    : WorkShift::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($shift->id);
                $record->company_id = $company->id;
                $record->fill($attributes);

                if ($record->isDirty()) {
                    if ($record->exists && $record->scheduleAssignments()->exists()) {
                        throw ValidationException::withMessages(['pattern' => 'This shift has assignment history. Create a new shift for changes.']);
                    }
                    $event = $record->exists ? 'updated' : 'created';
                    $record->save();
                    ActivityLogger::record("hr.schedule.shift.{$event}", $record, 'Work shift saved.');
                }

                return $record;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Another work shift already uses this code.']);
        }

        Inertia::flash('message', 'Work shift saved.');

        return to_route('hr.work-schedules.show', $record);
    }
}
