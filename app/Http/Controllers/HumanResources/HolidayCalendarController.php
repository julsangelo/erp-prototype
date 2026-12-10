<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveHolidayCalendarEntryRequest;
use App\Models\Company;
use App\Models\HolidayCalendarEntry;
use App\Models\Worksite;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class HolidayCalendarController extends Controller
{
    public function index(): Response
    {
        return $this->render(null);
    }

    public function show(HolidayCalendarEntry $holidayCalendarEntry): Response
    {
        abort_unless($holidayCalendarEntry->company_id === Company::current()->id, 404);

        return $this->render($holidayCalendarEntry);
    }

    private function render(?HolidayCalendarEntry $entry): Response
    {
        $company = Company::current();
        $entry?->load(['worksite' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'code', 'name')]);

        return Inertia::render('hr/holiday-calendars', [
            'entries' => HolidayCalendarEntry::query()->where('company_id', $company->id)
                ->with(['worksite' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'code', 'name')])
                ->orderByDesc('date')->orderBy('id')
                ->paginate(20, ['id', 'worksite_id', 'date', 'label', 'classification', 'is_active']),
            'entry' => $entry === null ? null : [
                ...$entry->only(['id', 'worksite_id', 'worksite', 'label', 'classification', 'source', 'reference', 'is_active']),
                'date' => $entry->date->toDateString(),
            ],
            'worksites' => Gate::allows('hr.schedules.manage')
                ? Worksite::query()->where('company_id', $company->id)->orderBy('code')->get(['id', 'code', 'name'])
                : [],
        ]);
    }

    public function store(SaveHolidayCalendarEntryRequest $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(SaveHolidayCalendarEntryRequest $request, HolidayCalendarEntry $holidayCalendarEntry): RedirectResponse
    {
        return $this->save($request, $holidayCalendarEntry);
    }

    private function save(SaveHolidayCalendarEntryRequest $request, ?HolidayCalendarEntry $entry): RedirectResponse
    {
        $company = Company::current();
        $attributes = $request->validated();
        $worksite = $attributes['worksite_id'] ?? null;
        if ($worksite !== null) {
            Worksite::query()->where('company_id', $company->id)->findOrFail($worksite);
        }

        $record = DB::transaction(function () use ($company, $attributes, $entry, $worksite): HolidayCalendarEntry {
            // Company-wide dates have a null worksite, so the unique index alone cannot serialize them.
            Company::query()->lockForUpdate()->findOrFail($company->id);
            $record = $entry === null
                ? new HolidayCalendarEntry
                : HolidayCalendarEntry::query()->where('company_id', $company->id)->findOrFail($entry->id);

            $duplicate = HolidayCalendarEntry::query()->where('company_id', $company->id)
                ->where('date', $attributes['date'])->where('worksite_id', $worksite)
                ->when($record->exists, fn ($query) => $query->whereKeyNot($record->id))->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['date' => 'This calendar already has an entry for that date.']);
            }

            $record->company_id = $company->id;
            $record->fill(['worksite_id' => null, ...$attributes]);
            if ($record->isDirty()) {
                $event = $record->exists ? 'updated' : 'created';
                $record->save();
                ActivityLogger::record("hr.schedule.holiday.{$event}", $record, 'Holiday calendar entry saved.');
            }

            return $record;
        }, attempts: 3);

        Inertia::flash('message', 'Holiday calendar entry saved.');

        return to_route('hr.holiday-calendars.show', $record);
    }
}
