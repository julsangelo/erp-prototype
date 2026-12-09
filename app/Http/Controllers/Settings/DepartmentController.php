<?php

namespace App\Http\Controllers\Settings;

use App\Approvals\ApproverDirectory;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SaveDepartmentRoutingRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Support\ActivityLogger;
use App\UserStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > Department heads & routing: for the departments HR maintains (HR > Departments owns code,
 * name and status), a named head and deputy (they approve "Head of requesting department" steps), a cost
 * centre code and the users assigned to each department. Inactive departments are listed, not editable.
 */
class DepartmentController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('settings.departments.manage');

        $departments = Department::query()
            ->with(['head:id,name', 'deputy:id,name', 'members:id,name,department_id'])
            ->where('company_id', Company::current()->id)
            ->orderBy('code')
            ->get();
        $codes = $departments->pluck('code', 'id');

        return Inertia::render('settings/departments', [
            'departments' => $departments->map(fn (Department $department): array => [
                ...$department->toOption(),
                'head' => $department->head === null ? null : ['id' => $department->head->id, 'name' => $department->head->name],
                'deputy' => $department->deputy === null ? null : ['id' => $department->deputy->id, 'name' => $department->deputy->name],
                'cost_centre_code' => $department->cost_centre_code,
                'members' => $department->members->sortBy('name')->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->values()->all(),
            ])->all(),
            'approvers' => array_map(fn (array $approver): array => ['id' => $approver['id'], 'name' => $approver['name']], ApproverDirectory::approvers(ApproverDirectory::headKeys())),
            'users' => User::query()
                ->where('status', UserStatus::Active)
                ->orderBy('name')
                ->get(['id', 'name', 'department_id'])
                ->map(fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'department_id' => $user->department_id,
                    'department_code' => $user->department_id === null ? null : ($codes[$user->department_id] ?? null),
                ])
                ->all(),
            'canViewHrDepartments' => Gate::allows('hr.organization.view'),
        ]);
    }

    /**
     * Save the routing fields only. Department records are created, renamed and deactivated through
     * HR's SaveDepartment, which never touches these fields.
     */
    public function update(SaveDepartmentRoutingRequest $request, Department $department): RedirectResponse
    {
        $actor = $request->user();

        DB::transaction(function () use ($request, $department, $actor): void {
            $department = Department::query()->whereKey($department->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($department);

            $department->fill([
                'head_user_id' => $request->headUserId(),
                'deputy_user_id' => $request->deputyUserId(),
                'cost_centre_code' => $request->costCentreCode(),
            ]);
            $department->updated_by = $actor instanceof User ? $actor->id : null;
            $department->save();
            $this->assignMembers($department, $request->userIds());

            $after = $this->snapshot($department);

            if ($before !== $after) {
                ActivityLogger::record('department.routing_updated', $department, "Updated the heads and routing of department {$department->code}.", [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Department routing saved.');

        return to_route('settings.departments.index');
    }

    /**
     * Make the given users the department's members: users listed move here from any other department
     * (a user belongs to one department at most), members left out lose their department. The head and
     * deputy are always members, even when the list leaves them out. A head or deputy of another active
     * department cannot be moved here (the request refuses it).
     *
     * @param  list<int>|null  $userIds  null = members unchanged (apart from the head and deputy)
     */
    private function assignMembers(Department $department, ?array $userIds): void
    {
        $leaders = array_values(array_filter([$department->head_user_id, $department->deputy_user_id], fn (?int $id): bool => $id !== null));

        if ($userIds === null) {
            $userIds = $leaders;
        } else {
            $userIds = array_values(array_unique([...$userIds, ...$leaders]));

            User::query()
                ->where('department_id', $department->id)
                ->whereNotIn('id', $userIds === [] ? [0] : $userIds)
                ->update(['department_id' => null]);
        }

        if ($userIds !== []) {
            User::query()->whereKey($userIds)->update(['department_id' => $department->id]);
        }
    }

    /**
     * @return array{head_user_id: int|null, deputy_user_id: int|null, cost_centre_code: string|null, user_ids: list<int>}
     */
    private function snapshot(Department $department): array
    {
        $userIds = User::query()->where('department_id', $department->id)->orderBy('id')->pluck('id')->all();

        return [
            'head_user_id' => $department->head_user_id,
            'deputy_user_id' => $department->deputy_user_id,
            'cost_centre_code' => $department->cost_centre_code,
            'user_ids' => array_values(array_map(intval(...), $userIds)),
        ];
    }
}
