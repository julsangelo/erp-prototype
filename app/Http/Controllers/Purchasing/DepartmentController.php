<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SaveDepartmentRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DepartmentController extends Controller
{
    public function store(SaveDepartmentRequest $request): RedirectResponse
    {
        $actor = $request->user();
        $department = new Department([
            'code' => $request->string('code')->value(),
            'name' => $request->string('name')->trim()->value(),
            'status' => RecordStatus::Active,
        ]);
        $department->company_id = Company::current()->id;
        $department->created_by = $actor instanceof User ? $actor->id : null;
        $department->updated_by = $department->created_by;
        $this->save($department);

        ActivityLogger::record('department.created', $department, "Created department {$department->code}.", [
            'after' => $department->toOption(),
        ]);

        Inertia::flash('message', 'Department added.');

        return to_route('purchasing.settings.edit');
    }

    public function update(SaveDepartmentRequest $request, Department $department): RedirectResponse
    {
        abort_unless($department->company_id === Company::current()->id, 404);
        $actor = $request->user();

        DB::transaction(function () use ($request, $department, $actor): void {
            $department = Department::query()->whereKey($department->id)->lockForUpdate()->firstOrFail();
            $before = $department->toOption();

            $department->fill([
                'code' => $request->string('code')->value(),
                'name' => $request->string('name')->trim()->value(),
                'status' => RecordStatus::from($request->string('status')->value()),
            ]);
            $department->updated_by = $actor instanceof User ? $actor->id : null;
            $this->save($department);

            $after = $department->toOption();

            if ($before !== $after) {
                ActivityLogger::record('department.updated', $department, "Updated department {$department->code}.", [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Department saved.');

        return to_route('purchasing.settings.edit');
    }

    private function save(Department $department): void
    {
        try {
            $department->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Another department already uses this code.']);
        }
    }
}
