<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveLeaveTypeRequest;
use App\Models\Company;
use App\Models\EmploymentClassification;
use App\Models\LeaveType;
use App\Support\ActivityLogger;
use App\Support\ShiftPattern;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LeaveTypeController extends Controller
{
    public function index(): Response
    {
        return $this->render(null);
    }

    public function show(LeaveType $leaveType): Response
    {
        abort_unless($leaveType->company_id === Company::current()->id, 404);

        return $this->render($leaveType);
    }

    public function store(SaveLeaveTypeRequest $request): RedirectResponse
    {
        return $this->save($request, null);
    }

    public function update(SaveLeaveTypeRequest $request, LeaveType $leaveType): RedirectResponse
    {
        return $this->save($request, $leaveType);
    }

    private function render(?LeaveType $type): Response
    {
        $company = Company::current();

        return Inertia::render('hr/leave-types', [
            'types' => LeaveType::query()->where('company_id', $company->id)->orderBy('code')
                ->paginate(20, ['id', 'code', 'name', 'treatment', 'is_active'])->withQueryString(),
            'selected' => $type?->only([
                'id', 'code', 'name', 'treatment', 'unit', 'employment_classification_id', 'minimum_service_days',
                'accrual_frequency', 'accrual_units', 'carryover_month', 'carryover_limit_units',
                'carryover_expiry_days', 'is_active',
            ]),
            'policyStartsOn' => $type?->policy_starts_on?->toDateString(),
            'classifications' => EmploymentClassification::query()->where('company_id', $company->id)->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    private function save(SaveLeaveTypeRequest $request, ?LeaveType $type): RedirectResponse
    {
        $company = Company::current();
        $attributes = $request->attributesForLeaveType();

        try {
            $record = DB::transaction(function () use ($company, $type, $attributes): LeaveType {
                $record = $type === null
                    ? new LeaveType
                    : LeaveType::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($type->id);
                $record->company_id = $company->id;
                $wasActive = $record->is_active;
                $record->fill($attributes);
                $today = now(ShiftPattern::DefaultTimezone)->toDateString();
                if ($record->exists && $record->balanceEntries()->exists()) {
                    if ($record->isDirty('treatment')) {
                        throw ValidationException::withMessages(['treatment' => 'This type has ledger history. Create another type to change its treatment.']);
                    }
                    if ($record->isDirty([
                        'accrual_frequency', 'accrual_units', 'carryover_month', 'carryover_limit_units', 'carryover_expiry_days',
                        'policy_starts_on', 'employment_classification_id', 'minimum_service_days',
                    ]) && $record->policy_starts_on !== null && $record->policy_starts_on->toDateString() < $today) {
                        throw ValidationException::withMessages(['policy_starts_on' => 'Use today or a future date when changing an existing automated policy.']);
                    }
                }
                if ($record->exists && ! $wasActive && $record->is_active && $record->policy_starts_on !== null
                    && $record->policy_starts_on->toDateString() < $today) {
                    $record->policy_starts_on = now(ShiftPattern::DefaultTimezone)->startOfDay();
                }
                if ($record->isDirty()) {
                    $event = $record->exists ? 'updated' : 'created';
                    $record->save();
                    ActivityLogger::record("hr.leave.type.{$event}", $record, 'Leave type saved.');
                }

                return $record;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Another leave type already uses this code.']);
        }

        Inertia::flash('message', 'Leave type saved.');

        return to_route('hr.leave-types.show', $record);
    }
}
