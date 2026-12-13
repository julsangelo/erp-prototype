<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SavePayrollGroupRequest;
use App\Http\Requests\HumanResources\SavePayrollPeriodRequest;
use App\Models\Company;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Support\ActivityLogger;
use App\Support\PayrollPolicy;
use App\Support\Timekeeping;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PayrollGroupController extends Controller
{
    public function index(): Response
    {
        return $this->render(null);
    }

    public function show(PayrollGroup $payrollGroup): Response
    {
        abort_unless($payrollGroup->company_id === Company::current()->id, 404);

        return $this->render($payrollGroup);
    }

    private function render(?PayrollGroup $group): Response
    {
        $groups = PayrollGroup::query()->where('company_id', Company::current()->id)
            ->orderBy('code')->paginate(20);

        return Inertia::render('hr/payroll-groups', [
            'groups' => $groups->through(fn (PayrollGroup $record): array => [
                'id' => $record->id,
                'code' => $record->code,
                'name' => $record->name,
                'pay_basis' => $record->pay_basis,
                'frequency' => $record->frequency,
                'run_policy_complete' => PayrollPolicy::missingRunInputs($record) === [],
            ]),
            'group' => $group?->only([
                'id', 'code', 'name', 'currency', 'timezone', 'pay_basis', 'frequency', 'proration_method',
                'scheduled_days', 'scheduled_hours', 'holiday_treatment', 'rounding_mode', 'rounding_scale',
                ...array_keys(PayrollPolicy::RUN_INPUTS),
            ]),
            'policyComplete' => $group !== null && PayrollPolicy::isComplete($group),
            'runPolicyComplete' => $group !== null && PayrollPolicy::missingRunInputs($group) === [],
            'periods' => $group?->periods()->orderByDesc('cutoff_start')
                ->paginate(15, ['id', 'cutoff_start', 'cutoff_end', 'pay_date', 'locked_at'], 'period_page')->withQueryString(),
            'options' => [
                'pay_basis' => PayrollPolicy::PAY_BASES,
                'frequency' => PayrollPolicy::FREQUENCIES,
                'proration_method' => PayrollPolicy::PRORATION_METHODS,
                'holiday_treatment' => PayrollPolicy::HOLIDAY_TREATMENTS,
                'rounding_mode' => PayrollPolicy::ROUNDING_MODES,
                ...PayrollPolicy::RUN_INPUTS,
                'max_rounding_scale' => PayrollPolicy::MAX_ROUNDING_SCALE,
            ],
        ]);
    }

    public function store(SavePayrollGroupRequest $request): RedirectResponse
    {
        return $this->saveGroup($request, null);
    }

    public function update(SavePayrollGroupRequest $request, PayrollGroup $payrollGroup): RedirectResponse
    {
        return $this->saveGroup($request, $payrollGroup);
    }

    private function saveGroup(SavePayrollGroupRequest $request, ?PayrollGroup $group): RedirectResponse
    {
        $company = Company::current();
        $attributes = $request->validated();

        try {
            $record = DB::transaction(function () use ($company, $group, $attributes): PayrollGroup {
                $record = $group === null
                    ? new PayrollGroup
                    : PayrollGroup::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($group->id);
                $record->company_id = $company->id;
                $record->fill($attributes);

                if ($record->isDirty()) {
                    $event = $record->exists ? 'updated' : 'created';
                    $record->save();
                    ActivityLogger::record("hr.payroll.group.{$event}", $record, 'Payroll group saved.');
                }

                return $record;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($group !== null) {
                throw $exception;
            }

            throw ValidationException::withMessages(['code' => 'Another payroll group already uses this code.']);
        }

        Inertia::flash('message', 'Payroll group saved.');

        return to_route('hr.payroll-groups.show', $record);
    }

    public function storePeriod(SavePayrollPeriodRequest $request, PayrollGroup $payrollGroup): RedirectResponse
    {
        return $this->savePeriod($request, $payrollGroup, null);
    }

    public function updatePeriod(SavePayrollPeriodRequest $request, PayrollGroup $payrollGroup, PayrollPeriod $period): RedirectResponse
    {
        return $this->savePeriod($request, $payrollGroup, $period);
    }

    public function lockPeriod(Request $request, PayrollGroup $payrollGroup, PayrollPeriod $period, Timekeeping $timekeeping): RedirectResponse
    {
        abort_unless($payrollGroup->company_id === Company::current()->id && $period->payroll_group_id === $payrollGroup->id, 404);
        $request->validate(['revision' => ['required', 'string', 'size:64']]);
        $timekeeping->lock($payrollGroup, $period, (string) $request->string('revision'), (int) $request->user()?->getAuthIdentifier());

        Inertia::flash('message', 'Payroll cutoff locked.');

        return to_route('hr.payroll-groups.periods.cutoff', [$payrollGroup, $period]);
    }

    private function savePeriod(SavePayrollPeriodRequest $request, PayrollGroup $group, ?PayrollPeriod $period): RedirectResponse
    {
        /** @var array{cutoff_start: string, cutoff_end: string, pay_date: string} $dates */
        $dates = $request->validated();
        $company = Company::current();

        DB::transaction(function () use ($group, $period, $dates, $company): void {
            // Lock the group even when it has no periods so concurrent inserts share a lock.
            $lockedGroup = PayrollGroup::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($group->id);
            $record = $period === null
                ? $lockedGroup->periods()->make()
                : $lockedGroup->periods()->findOrFail($period->id);

            if ($record->locked_at !== null) {
                throw ValidationException::withMessages(['cutoff_start' => 'This payroll cutoff is locked.']);
            }

            $overlap = $lockedGroup->periods()
                ->when($record->exists, fn ($query) => $query->where('id', '!=', $record->id))
                ->whereDate('cutoff_start', '<=', $dates['cutoff_end'])
                ->whereDate('cutoff_end', '>=', $dates['cutoff_start'])
                ->exists();

            if ($overlap) {
                throw ValidationException::withMessages(['cutoff_start' => 'This cutoff overlaps an existing regular payroll period.']);
            }

            $record->fill($dates);
            if ($record->isDirty()) {
                $event = $record->exists ? 'updated' : 'created';
                $record->save();
                ActivityLogger::record("hr.payroll.period.{$event}", $lockedGroup, 'Regular payroll period saved.');
            }
        }, attempts: 3);

        Inertia::flash('message', 'Regular payroll period saved.');

        return to_route('hr.payroll-groups.show', $group);
    }
}
