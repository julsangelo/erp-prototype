<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveJobPositionRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\JobPosition;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class JobPositionController extends Controller
{
    public function index(Request $request): Response
    {
        $company = Company::current();
        $search = $request->query('search');
        $status = $request->query('status');
        $departmentId = filter_var($request->query('department_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $filters = [
            'search' => is_string($search) ? mb_substr(trim($search), 0, 100) : '',
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : 'all',
            'department_id' => $departmentId ?: null,
        ];

        $departments = Department::query()->where('company_id', $company->id)->orderBy('code')->get();
        abort_if($departmentId && ! $departments->contains('id', $departmentId), 404);

        $pattern = '%'.$filters['search'].'%';
        $positions = JobPosition::query()->where('company_id', $company->id)
            ->with('department:id,code,name,status')
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(
                fn (Builder $match) => $match->whereLike('code', $pattern)->orWhereLike('title', $pattern),
            ))
            ->when($departmentId, fn (Builder $query) => $query->where('department_id', $departmentId))
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('is_active', $filters['status'] === 'active'))
            ->orderBy('code')
            ->paginate(20)->withQueryString();

        return Inertia::render('hr/positions', [
            'filters' => $filters,
            'departments' => $departments->map(fn (Department $department): array => $department->toOption()),
            'activeDepartments' => $departments->where('status', RecordStatus::Active)->values()
                ->map(fn (Department $department): array => $department->toOption()),
            'positions' => $positions->through(fn (JobPosition $position): array => [
                'id' => $position->id,
                'code' => $position->code,
                'title' => $position->title,
                'description' => $position->description,
                'is_active' => $position->is_active,
                'department' => $position->department->toOption(),
            ]),
        ]);
    }

    public function store(SaveJobPositionRequest $request): RedirectResponse
    {
        return $this->save(null, $request->validated());
    }

    public function update(SaveJobPositionRequest $request, JobPosition $position): RedirectResponse
    {
        return $this->save($position, $request->validated());
    }

    public function deactivate(JobPosition $position): RedirectResponse
    {
        return $this->save($position, ['is_active' => false]);
    }

    /** @param array<string, mixed> $attributes */
    private function save(?JobPosition $position, array $attributes): RedirectResponse
    {
        $company = Company::current();

        try {
            DB::transaction(function () use ($company, $position, $attributes): void {
                $record = $position === null
                    ? new JobPosition
                    : JobPosition::query()->where('company_id', $company->id)->whereKey($position->id)->lockForUpdate()->firstOrFail();

                if (isset($attributes['department_id'])) {
                    $department = Department::query()->whereKey($attributes['department_id'])->lockForUpdate()->first();
                    abort_if($department !== null && $department->company_id !== $company->id, 404);

                    $newDepartment = ! $record->exists || $record->department_id !== (int) $attributes['department_id'];
                    $reactivating = ! $record->is_active && filter_var($attributes['is_active'] ?? false, FILTER_VALIDATE_BOOL);
                    if ($department === null || (($newDepartment || $reactivating) && $department->status !== RecordStatus::Active)) {
                        throw ValidationException::withMessages(['department_id' => 'Select an active department.']);
                    }
                }

                $record->fill($attributes);
                $created = ! $record->exists;
                $record->company_id = $company->id;
                $deactivated = ! $created && $record->isDirty('is_active') && ! $record->is_active;

                if ($record->isDirty()) {
                    $record->save();
                    $event = $created ? 'created' : ($deactivated ? 'deactivated' : 'updated');
                    ActivityLogger::record("hr.position.{$event}", $record, 'Job position saved.');
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Another position already uses this code.']);
        }

        Inertia::flash('message', 'Job position saved.');

        return to_route('hr.positions.index');
    }
}
