<?php

namespace App\Http\Controllers\HumanResources;

use App\Approvals\ApprovalService;
use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveLeaveRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Support\LeaveRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** @phpstan-import-type HalfDay from LeaveRequests */
class LeaveRequestController extends Controller
{
    public function __construct(private readonly LeaveRequests $leaves) {}

    public function index(Request $request): Response
    {
        $actor = $this->reader($request);
        $company = Company::current();
        $canRequest = Gate::allows('hr.leave.request');
        $assigned = Gate::allows('hr.leave.approve') && $request->query('tab') === 'assigned';
        $requests = $this->leaves->visibleTo($company, $actor);
        if ($assigned) {
            $this->leaves->assignedTo($requests, $company, $actor)->where('status', LeaveRequest::Submitted);
        }

        return Inertia::render('hr/leave-requests/index', [
            'requests' => $requests->with(['employee:id,legal_name,display_name', 'leaveType:id,name'])->latest('id')->paginate(20)->withQueryString()
                ->through($this->summary(...)),
            'tab' => $assigned ? 'assigned' : 'all',
            'employees' => $canRequest ? Employee::query()->forCompany($company)->where('status', Employee::ACTIVE)
                ->orderBy('legal_name')->get(['id', 'employee_number', 'display_name', 'legal_name'])
                ->map(fn (Employee $employee): array => [
                    'id' => $employee->id,
                    'label' => ($employee->display_name ?? $employee->legal_name).' · '.$employee->employee_number,
                ]) : [],
            'types' => $canRequest ? $this->types($company->id) : [],
        ]);
    }

    public function show(Request $request, LeaveRequest $leaveRequest, ApprovalService $approvals): Response
    {
        $actor = $this->reader($request);
        $company = Company::current();
        $leave = $this->leaves->visibleTo($company, $actor)
            ->with(['employee:id,legal_name,display_name,user_id', 'leaveType:id,name'])->findOrFail($leaveRequest->id);
        $requested = $leave->requested_by === $actor->id && Gate::allows('hr.leave.request');
        $editable = $requested && in_array($leave->status, [LeaveRequest::Draft, LeaveRequest::Submitted], true);
        $step = $this->leaves->steps($leave)->where('revision', $leave->revision)->where('status', ApprovalStepStatus::Waiting)->first();
        $canReview = $step !== null && $approvals->canAct($actor, $step, $leave);

        $userIds = collect($leave->history)->pluck('actor_id')->merge(collect($leave->history)->pluck('assigned_user_id'))->filter()->unique();
        $names = User::query()->whereKey($userIds->all())->pluck('name', 'id');
        $typeNames = LeaveType::query()->where('company_id', $leave->company_id)
            ->whereKey(collect($leave->history)->pluck('leave_type_id')->filter()->unique()->all())->pluck('name', 'id');

        return Inertia::render('hr/leave-requests/show', [
            'leave' => [...$this->summary($leave),
                'employee_id' => $leave->employee_id,
                'leave_type_id' => $leave->leave_type_id,
                'revision' => $leave->revision,
                'half_days' => $leave->half_days,
            ],
            'history' => array_map(fn (array $event): array => [
                'event' => $event['event'],
                'revision' => $event['revision'],
                'at' => $event['at'],
                'reason' => $event['reason'] ?? null,
                'actor' => $names[$event['actor_id']] ?? null,
                'assignee' => $names[$event['assigned_user_id'] ?? 0] ?? null,
                'leave_type' => $typeNames[$event['leave_type_id'] ?? 0] ?? null,
                'starts_on' => $event['starts_on'] ?? null,
                'ends_on' => $event['ends_on'] ?? null,
                'half_days' => $event['half_days'] ?? [],
                'duration_units' => $event['duration_units'] ?? null,
            ], $leave->history),
            'assignment' => $step === null ? null : [
                'name' => $names[$step->assigned_user_id ?? 0] ?? null,
                'resolved' => $this->leaves->hasEligibleAssignee($leave, $step),
            ],
            'reviewStep' => $canReview ? $step->id : null,
            'editable' => $editable,
            'cancellable' => in_array($leave->status, [LeaveRequest::Draft, LeaveRequest::Submitted], true)
                && $this->leaves->mayCancel($leave, $actor),
            'reversible' => $leave->status === LeaveRequest::Approved && Gate::allows('hr.leave.manage'),
            'types' => $editable ? $this->types($company->id, $leave->leave_type_id) : [],
        ]);
    }

    public function store(SaveLeaveRequest $request): RedirectResponse
    {
        $leave = $this->leaves->draft($this->actor($request), $request->integer('employee_id'), $this->details($request));

        return $this->saved($leave, 'Leave draft created.');
    }

    public function update(SaveLeaveRequest $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $leave = $this->leaves->revise($leaveRequest, $this->actor($request), $request->integer('revision'), $this->details($request));

        return $this->saved($leave, 'Leave draft saved.');
    }

    public function submit(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        $leave = $this->leaves->submit($leaveRequest, $this->actor($request), $request->integer('revision'));

        return $this->saved($leave, 'Leave request submitted for review.');
    }

    public function approve(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $request->validate(['revision' => ['required', 'integer', 'min:1'], 'step' => ['required', 'integer', 'min:1']]);
        $leave = $this->leaves->review($leaveRequest, $this->actor($request), $request->integer('revision'), $request->integer('step'));

        return $this->saved($leave, 'Leave request approved.');
    }

    public function reject(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'step' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:1000'],
        ], ['reason.required' => 'Give a reason for rejecting this request.']);
        $leave = $this->leaves->review($leaveRequest, $this->actor($request), $request->integer('revision'), $request->integer('step'), $request->string('reason')->toString());

        return $this->saved($leave, 'Leave request rejected.');
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        $actor = $this->actor($request);
        $leave = $this->leaves->cancel($leaveRequest, $actor, $request->integer('revision'));

        return $this->leaves->visibleTo(Company::current(), $actor)->whereKey($leave->id)->exists()
            ? $this->saved($leave, 'Leave request cancelled.')
            : to_route('home');
    }

    public function reverse(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:1000']]);
        $leave = $this->leaves->reverse($leaveRequest, $this->actor($request), $request->integer('revision'), $request->string('reason')->toString());

        return Gate::allows('hr.leave.view')
            ? $this->saved($leave, 'Leave approval reversed.')
            : to_route('home');
    }

    /** @return array{leave_type_id: int, starts_on: string, ends_on: string, half_days: list<HalfDay>} */
    private function details(SaveLeaveRequest $request): array
    {
        return [
            'leave_type_id' => $request->integer('leave_type_id'),
            'starts_on' => $request->string('starts_on')->toString(),
            'ends_on' => $request->string('ends_on')->toString(),
            'half_days' => $request->validated('half_days'),
        ];
    }

    /** @return list<array{id: int, label: string}> */
    private function types(int $companyId, ?int $current = null): array
    {
        return array_values(LeaveType::query()->where('company_id', $companyId)
            ->where(fn ($query) => $query->where('is_active', true)->when($current !== null, fn ($query) => $query->orWhere('id', $current)))
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn (LeaveType $type): array => ['id' => $type->id, 'label' => $type->name])->all());
    }

    /** @return array{id: int, employee_name: string, leave_type: string, starts_on: string, ends_on: string, status: string, duration_units: int|null} */
    private function summary(LeaveRequest $leave): array
    {
        return [
            'id' => $leave->id,
            'employee_name' => $leave->employee->display_name ?? $leave->employee->legal_name,
            'leave_type' => $leave->leaveType->name,
            'starts_on' => $leave->starts_on->toDateString(),
            'ends_on' => $leave->ends_on->toDateString(),
            'status' => $leave->status,
            'duration_units' => $leave->duration_units,
        ];
    }

    private function reader(Request $request): User
    {
        Gate::allowIf(Gate::any(['hr.leave.view', 'hr.leave.request', 'hr.leave.approve']));

        return $this->actor($request);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function saved(LeaveRequest $leave, string $message): RedirectResponse
    {
        Inertia::flash('message', $message);

        return to_route('hr.leave-requests.show', $leave);
    }
}
