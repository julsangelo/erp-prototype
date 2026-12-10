<?php

namespace App\Support;

use App\Approvals\ApprovalService;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type HalfDay array{date: string, portion: 'first'|'second'}
 * @phpstan-type RequestDetails array{leave_type_id: int, starts_on: string, ends_on: string, half_days: list<HalfDay>}
 */
final readonly class LeaveRequests
{
    public function __construct(
        private ApprovalService $approvals,
        private EmploymentHistory $employment,
        private LeaveDuration $duration,
        private LeaveBalance $balance,
    ) {}

    /** @return Builder<LeaveRequest> */
    public function visibleTo(Company $company, User $actor): Builder
    {
        $requests = LeaveRequest::query()->where('company_id', $company->id);
        if (Gate::forUser($actor)->allows('hr.leave.view')) {
            return $requests;
        }

        return $requests->where(function (Builder $query) use ($company, $actor): void {
            $query->whereRaw('1 = 0');
            if (Gate::forUser($actor)->allows('hr.leave.request')) {
                $query->orWhere('requested_by', $actor->id);
            }
            if (Gate::forUser($actor)->allows('hr.leave.approve')) {
                $query->orWhere(fn (Builder $directReport) => $this->assignedTo($directReport, $company, $actor));
            }
        });
    }

    /**
     * @param  Builder<LeaveRequest>  $requests
     * @return Builder<LeaveRequest>
     */
    public function assignedTo(Builder $requests, Company $company, User $actor): Builder
    {
        $team = $this->employment->teamRosterAt($company, $this->today(), $actor->id)
            ->whereColumn('employees.id', '!=', 'team_manager.id')->select('employees.id');
        $assigned = ApprovalStep::query()->select('document_id')
            ->where('company_id', $company->id)->where('document_type', ApprovalDocumentType::LeaveRequest)
            ->where('assigned_user_id', $actor->id)->whereColumn('approval_steps.revision', 'leave_requests.revision');

        return $requests->whereIn('employee_id', $team)->whereIn('id', $assigned);
    }

    /** @param RequestDetails $details */
    public function draft(User $actor, int $employeeId, array $details): LeaveRequest
    {
        Gate::forUser($actor)->authorize('hr.leave.request');
        $company = Company::current();
        Employee::query()->forCompany($company)->findOrFail($employeeId);
        LeaveType::query()->where('company_id', $company->id)->findOrFail($details['leave_type_id']);

        return DB::transaction(function () use ($company, $actor, $employeeId, $details): LeaveRequest {
            $leave = new LeaveRequest($details);
            $leave->company_id = $company->id;
            $leave->employee_id = $employeeId;
            $leave->requested_by = $actor->id;
            $this->record($leave, $actor, 'created');

            return $leave;
        }, attempts: 3);
    }

    /** @param RequestDetails $details */
    public function revise(LeaveRequest $leave, User $actor, int $revision, array $details): LeaveRequest
    {
        $this->authorizeRequester($leave, $actor);

        return $this->change($leave, $revision, function (LeaveRequest $current) use ($actor, $details): void {
            $this->requireStatus($current, [LeaveRequest::Draft, LeaveRequest::Submitted]);
            LeaveType::query()->where('company_id', $current->company_id)->findOrFail($details['leave_type_id']);

            if ($current->status === LeaveRequest::Submitted) {
                $this->ensureUnlocked($current, array_keys($current->working_days ?? []));
                $this->release($current, $actor);
                $this->skipStep($current);
                $this->record($current, $actor, 'withdrawn_for_revision');
            }

            $current->fill($details);
            $current->revision++;
            $current->status = LeaveRequest::Draft;
            $current->working_days = null;
            $current->payroll_groups_by_date = null;
            $current->duration_units = null;
            $this->record($current, $actor, 'revised');
        });
    }

    public function submit(LeaveRequest $leave, User $actor, int $revision): LeaveRequest
    {
        $this->authorizeRequester($leave, $actor);

        return $this->change($leave, $revision, function (LeaveRequest $current) use ($actor): void {
            $this->requireStatus($current, [LeaveRequest::Draft]);
            $this->validate($current->employee->status === Employee::ACTIVE, 'employee_id', 'Choose an active employee.');
            $this->validate($current->leaveType->is_active, 'leave_type_id', 'Choose an active leave type.');

            $assignee = $this->eligibleManager($current);
            if ($assignee === null) {
                throw ValidationException::withMessages(['approval' => 'Approval setup is unresolved. Assign the employee an active direct manager with leave approval permission who is neither the requester nor the employee.']);
            }

            $portions = array_column($current->half_days, 'portion', 'date');
            $dates = $this->duration->workingDates($current->employee, $current->starts_on->toDateString(), $current->ends_on->toDateString(), array_keys($portions));
            $days = [];
            foreach ($dates as $date) {
                $days[$date] = match ($portions[$date] ?? null) {
                    'first' => 1, 'second' => 2, default => 3,
                };
            }

            $current->payroll_groups_by_date = $this->payrollGroupsByDate($current->employee, $dates);
            $this->ensureUnlocked($current, $dates, $current->payroll_groups_by_date);
            $this->ensureNoOverlap($current, $days);
            $units = count($days) * 2 - count($portions);

            $this->balance->reserve($current->employee, $current->leaveType, $this->ledgerKey($current),
                $units, $this->today(), $actor->id, $dates[0]);
            $current->working_days = $days;
            $current->duration_units = $units;
            $current->status = LeaveRequest::Submitted;
            $this->approvals->start($current, $assignee->id);
            $this->record($current, $actor, 'submitted', assignedUserId: $assignee->id);
        });
    }

    public function review(LeaveRequest $leave, User $actor, int $revision, int $stepId, ?string $rejectionReason = null): LeaveRequest
    {
        Gate::forUser($actor)->authorize('hr.leave.approve');
        $this->visibleTo(Company::current(), $actor)->whereKey($leave->id)->firstOrFail();

        return $this->change($leave, $revision, function (LeaveRequest $current) use ($actor, $stepId, $rejectionReason): void {
            $this->requireStatus($current, [LeaveRequest::Submitted]);
            $step = $this->steps($current)->findOrFail($stepId);
            $this->validate($step->revision === $current->revision, 'revision', 'This revision changed. Open the latest request before reviewing.');
            if ($rejectionReason === null) {
                $this->approvals->approve($current, $actor, expected: $step);
            } else {
                $this->approvals->reject($current, $actor, $rejectionReason, expected: $step);
            }
        });
    }

    public function cancel(LeaveRequest $leave, User $actor, int $revision): LeaveRequest
    {
        abort_unless($this->mayCancel($leave, $actor), 403);

        return $this->change($leave, $revision, function (LeaveRequest $current) use ($actor): void {
            $this->requireStatus($current, [LeaveRequest::Draft, LeaveRequest::Submitted]);
            if ($current->status === LeaveRequest::Submitted) {
                $this->ensureUnlocked($current, array_keys($current->working_days ?? []));
                $this->release($current, $actor);
                $this->skipStep($current);
            }
            $current->status = LeaveRequest::Cancelled;
            $this->record($current, $actor, 'cancelled');
        });
    }

    public function mayCancel(LeaveRequest $leave, User $actor): bool
    {
        $gate = Gate::forUser($actor);

        return $gate->allows('hr.leave.manage')
            || ($leave->requested_by === $actor->id && $gate->allows('hr.leave.request'));
    }

    public function reverse(LeaveRequest $leave, User $actor, int $revision, string $reason): LeaveRequest
    {
        Gate::forUser($actor)->authorize('hr.leave.manage');
        $this->validate(trim($reason) !== '', 'reason', 'Give a reason for reversing this approval.');

        return $this->change($leave, $revision, function (LeaveRequest $current) use ($actor, $reason): void {
            $this->requireStatus($current, [LeaveRequest::Approved]);
            $this->ensureUnlocked($current, array_keys($current->working_days ?? []));
            $this->release($current, $actor);
            $current->status = LeaveRequest::Cancelled;
            $this->record($current, $actor, 'reversed', trim($reason));
        });
    }

    /** Runs inside the approval transaction while the employee and request are locked. */
    public function finishReview(LeaveRequest $leave, User $actor, string $decision, ?string $reason = null): void
    {
        $this->ensureUnlocked($leave, array_keys($leave->working_days ?? []));
        if ($decision === LeaveRequest::Approved) {
            $this->balance->approve($leave->employee, $leave->leaveType, $this->ledgerKey($leave), $this->postingDate($leave), $actor->id);
        } else {
            $this->release($leave, $actor);
        }
        $leave->status = $decision;
        $this->record($leave, $actor, $decision, $reason);
    }

    /** @return Builder<ApprovalStep> */
    public function steps(LeaveRequest $leave): Builder
    {
        return ApprovalStep::query()->where('company_id', $leave->company_id)
            ->where('document_type', ApprovalDocumentType::LeaveRequest)->where('document_id', $leave->id);
    }

    public function isDirectManager(LeaveRequest $leave, User $actor): bool
    {
        return $this->manager($leave)?->id === $actor->id;
    }

    public function hasEligibleAssignee(LeaveRequest $leave, ApprovalStep $step): bool
    {
        $manager = $this->eligibleManager($leave);

        return $manager !== null && $manager->id === $step->assigned_user_id;
    }

    private function eligibleManager(LeaveRequest $leave): ?User
    {
        $manager = $this->manager($leave);
        if ($manager === null || ! $manager->hasPermission('hr.leave.approve') || in_array($manager->id, $leave->approvalBlockedUserIds(), true)) {
            return null;
        }

        return $manager;
    }

    private function manager(LeaveRequest $leave): ?User
    {
        $managerId = $this->employment->assignmentAt($leave->employee, $this->today())?->manager_id;
        if ($managerId === null) {
            return null;
        }

        $userId = Employee::query()->where('company_id', $leave->company_id)
            ->where('status', Employee::ACTIVE)->whereKey($managerId)->value('user_id');

        return $userId === null ? null : User::query()->find((int) $userId);
    }

    /** @param callable(LeaveRequest): void $action */
    private function change(LeaveRequest $leave, int $revision, callable $action): LeaveRequest
    {
        $company = Company::current();
        abort_unless($leave->company_id === $company->id, 404);

        return DB::transaction(function () use ($company, $leave, $revision, $action): LeaveRequest {
            // The employee lock serializes overlapping requests, even across leave banks.
            $employee = Employee::query()->forCompany($company)->lockForUpdate()->findOrFail($leave->employee_id);
            $current = LeaveRequest::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($leave->id);
            $current->setRelation($current->employee()->getRelationName(), $employee);
            $this->validate($revision === $current->revision, 'revision', 'This revision changed. Open the latest request before continuing.');
            $action($current);

            return $current;
        }, attempts: 3);
    }

    /** @param array<string, int> $days */
    private function ensureNoOverlap(LeaveRequest $leave, array $days): void
    {
        $existing = LeaveRequest::query()->where('company_id', $leave->company_id)
            ->where('employee_id', $leave->employee_id)->whereKeyNot($leave->id)
            ->whereIn('status', [LeaveRequest::Submitted, LeaveRequest::Approved])
            ->where('starts_on', '<=', $leave->ends_on->toDateString())
            ->where('ends_on', '>=', $leave->starts_on->toDateString())->get(['working_days']);

        foreach ($existing as $request) {
            foreach (array_intersect_key($days, $request->working_days ?? []) as $date => $portion) {
                $this->validate(($portion & $request->working_days[$date]) === 0, 'starts_on', 'This leave overlaps a submitted or approved request.');
            }
        }
    }

    /**
     * @param  non-empty-list<string>  $dates
     * @return array<string, int>
     */
    private function payrollGroupsByDate(Employee $employee, array $dates): array
    {
        $start = $dates[0];
        $end = $dates[count($dates) - 1];
        $assignment = $this->employment->assignmentAt($employee, $start);
        $groupId = $assignment === null ? $employee->payroll_group_id : $assignment->payroll_group_id;
        $revisions = $employee->employmentAssignments()->where('effective_from', '>', $start)
            ->where('effective_from', '<=', $end)->orderBy('effective_from')->get();
        $groups = [];
        $next = $revisions->shift();
        foreach ($dates as $date) {
            while ($next !== null && $next->effective_from <= $date) {
                $groupId = $next->payroll_group_id;
                $next = $revisions->shift();
            }
            if ($groupId !== null) {
                $groups[$date] = $groupId;
            }
        }

        return $groups;
    }

    /**
     * @param  list<string>  $dates
     * @param  array<string, int>|null  $currentGroups
     */
    private function ensureUnlocked(LeaveRequest $leave, array $dates, ?array $currentGroups = null): void
    {
        if ($dates === []) {
            return;
        }

        sort($dates);
        $groupsByDate = [];
        foreach ([$leave->payroll_groups_by_date ?? [], $currentGroups ?? $this->payrollGroupsByDate($leave->employee, $dates)] as $groups) {
            foreach ($groups as $date => $groupId) {
                $groupsByDate[$groupId][$date] = true;
            }
        }

        $groupIds = PayrollGroup::query()->where('company_id', $leave->company_id)
            ->whereKey(array_keys($groupsByDate))->orderBy('id')->sharedLock()->pluck('id');
        $start = $dates[0];
        $end = $dates[count($dates) - 1];
        $periods = PayrollPeriod::query()->whereIn('payroll_group_id', $groupIds)
            ->whereNotNull('locked_at')->where('cutoff_start', '<=', $end)->where('cutoff_end', '>=', $start)
            ->sharedLock()->get();
        foreach ($periods as $period) {
            foreach (array_keys($groupsByDate[$period->payroll_group_id]) as $date) {
                $this->validate($date < $period->cutoff_start->toDateString() || $date > $period->cutoff_end->toDateString(),
                    'payroll', 'This leave includes a locked payroll cutoff. Record any correction as a later adjustment.');
            }
        }
    }

    private function skipStep(LeaveRequest $leave): void
    {
        $this->steps($leave)->where('revision', $leave->revision)->where('status', ApprovalStepStatus::Waiting)
            ->update(['status' => ApprovalStepStatus::Skipped->value]);
    }

    private function release(LeaveRequest $leave, User $actor): void
    {
        $this->balance->cancel($leave->employee, $leave->leaveType, $this->ledgerKey($leave), $this->postingDate($leave), $actor->id);
    }

    private function ledgerKey(LeaveRequest $leave): string
    {
        return "leave-request:{$leave->id}:{$leave->revision}";
    }

    private function postingDate(LeaveRequest $leave): string
    {
        $latest = $this->balance->entries($leave->employee)->where('leave_type_id', $leave->leave_type_id)
            ->orderByDesc('id')->first();

        return max($this->today(), $latest?->effective_on->toDateString() ?? '');
    }

    private function record(LeaveRequest $leave, User $actor, string $event, ?string $reason = null, ?int $assignedUserId = null): void
    {
        $entry = ['event' => $event, 'actor_id' => $actor->id, 'revision' => $leave->revision, 'at' => now()->toIso8601String()];
        if ($reason !== null) {
            $entry['reason'] = $reason;
        }
        if ($assignedUserId !== null && $leave->duration_units !== null) {
            $entry += [
                'assigned_user_id' => $assignedUserId,
                'leave_type_id' => $leave->leave_type_id,
                'starts_on' => $leave->starts_on->toDateString(),
                'ends_on' => $leave->ends_on->toDateString(),
                'half_days' => $leave->half_days,
                'duration_units' => $leave->duration_units,
            ];
        }
        $leave->history = [...$leave->history, $entry];
        $leave->save();

        ActivityLogger::record("hr.leave.request.{$event}", $leave, 'Leave request status recorded.', ['revision' => $leave->revision]);
    }

    private function authorizeRequester(LeaveRequest $leave, User $actor): void
    {
        Gate::forUser($actor)->authorize('hr.leave.request');
        abort_unless($leave->company_id === Company::current()->id, 404);
        abort_unless($actor->id === $leave->requested_by, 403);
    }

    /** @param list<string> $allowed */
    private function requireStatus(LeaveRequest $leave, array $allowed): void
    {
        $this->validate(in_array($leave->status, $allowed, true), 'status', 'This request is no longer in a state that allows this action.');
    }

    private function today(): string
    {
        return now(ShiftPattern::DefaultTimezone)->toDateString();
    }

    private function validate(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
