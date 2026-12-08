<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveDepartmentRequest;
use App\Http\Requests\HumanResources\SaveWorksiteRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Models\Worksite;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use App\Support\SaveDepartment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    public function worksites(Request $request): Response
    {
        $filters = $this->filters($request);
        $query = Worksite::query()->where('company_id', Company::current()->id);
        $this->search($query, $filters['search']);
        if ($filters['status'] !== 'all') {
            $query->where('is_active', $filters['status'] === 'active');
        }

        return Inertia::render('hr/organization', [
            'section' => 'worksites',
            'filters' => $filters,
            'records' => $query->orderBy('code')->paginate(20)->withQueryString()->through(fn (Worksite $worksite): array => [
                'id' => $worksite->id,
                'code' => $worksite->code,
                'name' => $worksite->name,
                'address' => $worksite->address,
                'timezone' => $worksite->timezone,
                'status' => $worksite->is_active ? 'active' : 'inactive',
            ]),
        ]);
    }

    public function departments(Request $request): Response
    {
        $filters = $this->filters($request);
        $query = Department::query()->where('company_id', Company::current()->id);
        $this->search($query, $filters['search']);
        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status'] === 'active' ? RecordStatus::Active : RecordStatus::Archived);
        }

        return Inertia::render('hr/organization', [
            'section' => 'departments',
            'filters' => $filters,
            'records' => $query->orderBy('code')->paginate(20)->withQueryString()->through(fn (Department $department): array => $department->toOption()),
        ]);
    }

    public function storeWorksite(SaveWorksiteRequest $request): RedirectResponse
    {
        return $this->saveWorksite($request, null, $request->validated());
    }

    public function updateWorksite(SaveWorksiteRequest $request, Worksite $worksite): RedirectResponse
    {
        return $this->saveWorksite($request, $worksite, $request->validated());
    }

    public function deactivateWorksite(Request $request, Worksite $worksite): RedirectResponse
    {
        return $this->saveWorksite($request, $worksite, ['is_active' => false]);
    }

    public function storeDepartment(SaveDepartmentRequest $request, SaveDepartment $save): RedirectResponse
    {
        $save->save(null, [
            'code' => $request->string('code')->value(),
            'name' => $request->string('name')->trim()->value(),
            'status' => RecordStatus::Active,
        ], $this->actor($request), fromHr: true);
        Inertia::flash('message', 'Department added.');

        return to_route('hr.departments.index');
    }

    public function updateDepartment(SaveDepartmentRequest $request, Department $department, SaveDepartment $save): RedirectResponse
    {
        $attributes = [
            'code' => $request->string('code')->value(),
            'name' => $request->string('name')->trim()->value(),
        ];
        if ($request->has('status')) {
            $attributes['status'] = RecordStatus::from($request->string('status')->value());
        }
        $save->save($department, $attributes, $this->actor($request), fromHr: true);
        Inertia::flash('message', 'Department saved.');

        return to_route('hr.departments.index');
    }

    public function deactivateDepartment(Request $request, Department $department, SaveDepartment $save): RedirectResponse
    {
        $save->save($department, ['status' => RecordStatus::Archived], $this->actor($request), fromHr: true);
        Inertia::flash('message', 'Department deactivated.');

        return to_route('hr.departments.index');
    }

    /** @return array{search: string, status: string} */
    private function filters(Request $request): array
    {
        $status = $request->query('status');
        $search = $request->query('search');

        return [
            'search' => is_string($search) ? mb_substr(trim($search), 0, 100) : '',
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : 'all',
        ];
    }

    /** @param Builder<Worksite>|Builder<Department> $query */
    private function search(Builder $query, string $search): void
    {
        if ($search !== '') {
            $query->where(fn (Builder $records) => $records->whereLike('code', "%{$search}%")->orWhereLike('name', "%{$search}%"));
        }
    }

    /** @param array<string, mixed> $attributes */
    private function saveWorksite(Request $request, ?Worksite $worksite, array $attributes): RedirectResponse
    {
        $company = Company::current();
        $actor = $this->actor($request);

        try {
            DB::transaction(function () use ($company, $worksite, $actor, $attributes): void {
                $record = $worksite === null
                    ? new Worksite
                    : Worksite::query()->where('company_id', $company->id)->whereKey($worksite->id)->lockForUpdate()->firstOrFail();
                $creating = ! $record->exists;
                $record->fill($attributes);
                $changed = $record->isDirty();
                if ($creating) {
                    $record->company_id = $company->id;
                    $record->created_by = $actor?->id;
                }
                $record->updated_by = $actor?->id;
                $record->save();

                if ($creating || $changed) {
                    $event = $creating ? 'hr.worksite.created' : 'hr.worksite.updated';
                    ActivityLogger::record($event, $record, 'Worksite saved.');
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Another worksite already uses this code.']);
        }

        Inertia::flash('message', 'Worksite saved.');

        return to_route('hr.worksites.index');
    }

    private function actor(Request $request): ?User
    {
        $actor = $request->user();

        return $actor instanceof User ? $actor : null;
    }
}
