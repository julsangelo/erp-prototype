<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SaveDepartmentRequest;
use App\Models\Department;
use App\Models\User;
use App\Purchasing\Enums\RecordStatus;
use App\Support\SaveDepartment;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class DepartmentController extends Controller
{
    public function store(SaveDepartmentRequest $request, SaveDepartment $save): RedirectResponse
    {
        $actor = $request->user();
        $save->save(null, [
            'code' => $request->string('code')->value(),
            'name' => $request->string('name')->trim()->value(),
            'status' => RecordStatus::Active,
        ], $actor instanceof User ? $actor : null);

        Inertia::flash('message', 'Department added.');

        return to_route('purchasing.settings.edit');
    }

    public function update(SaveDepartmentRequest $request, Department $department, SaveDepartment $save): RedirectResponse
    {
        $actor = $request->user();
        $save->save($department, [
            'code' => $request->string('code')->value(),
            'name' => $request->string('name')->trim()->value(),
            'status' => RecordStatus::from($request->string('status')->value()),
        ], $actor instanceof User ? $actor : null);

        Inertia::flash('message', 'Department saved.');

        return to_route('purchasing.settings.edit');
    }
}
