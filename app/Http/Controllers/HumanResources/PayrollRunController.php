<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\StorePayrollRunRequest;
use App\Models\Company;
use App\Models\PayrollGroup;
use App\Models\PayrollRun;
use App\Support\ActivityLogger;
use App\Support\PayrollRunReadiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PayrollRunController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('hr/payroll-runs/index', [
            'runs' => $this->runs(Company::current())->with(['group:id,code,name', 'period:id,cutoff_start,cutoff_end'])
                ->orderByDesc('pay_date')->orderByDesc('id')->paginate(20)->through($this->serialize(...)),
            'types' => PayrollRun::TYPES,
        ]);
    }

    public function create(Request $request): Response
    {
        $company = Company::current();
        $groupId = $request->validate(['group' => ['nullable', 'integer', 'min:1']])['group'] ?? null;
        $group = $groupId === null ? null : $this->groups($company)->findOrFail((int) $groupId);

        return Inertia::render('hr/payroll-runs/create', [
            'groups' => $this->groups($company)->orderBy('code')->get(['id', 'code', 'name']),
            'groupId' => $group?->id,
            'periods' => $group?->periods()->orderByDesc('cutoff_start')->paginate(20, ['id', 'cutoff_start', 'cutoff_end', 'pay_date', 'locked_at'])->withQueryString(),
            'originals' => $group === null ? [] : $this->runs($company)->where('payroll_group_id', $group->id)
                ->where('run_type', PayrollRun::Regular)->orderByDesc('id')->get(['id', 'payroll_period_id']),
            'types' => PayrollRun::TYPES,
        ]);
    }

    public function show(PayrollRun $payrollRun, PayrollRunReadiness $readiness): Response
    {
        $company = Company::current();
        abort_unless($payrollRun->company_id === $company->id, 404);
        $payrollRun->load(['group', 'period']);
        abort_unless($payrollRun->group->company_id === $company->id && $payrollRun->period->payroll_group_id === $payrollRun->payroll_group_id, 404);

        $draft = $payrollRun->state === PayrollRun::Draft ? $readiness->inspect($company, $payrollRun) : null;
        $canManage = Gate::allows('hr.payroll.runs.manage');
        $calendarChanged = $payrollRun->run_type === PayrollRun::Regular && ! $payrollRun->pay_date->eq($payrollRun->period->pay_date);
        $cutoffChanged = ($draft['cutoff_revision'] ?? null) !== $payrollRun->source_cutoff_revision;

        return Inertia::render('hr/payroll-runs/show', [
            'run' => [
                ...$this->serialize($payrollRun),
                'original_run_id' => $payrollRun->original_run_id,
                'reason' => $canManage ? $payrollRun->reason : null,
            ],
            'types' => PayrollRun::TYPES,
            'readiness' => $draft,
            'sourceCutoffRevision' => $payrollRun->source_cutoff_revision,
            'canRefreshInputs' => $canManage && $draft !== null && ($calendarChanged || $cutoffChanged),
            'frozenSummary' => $payrollRun->state === PayrollRun::Calculated && $payrollRun->frozen_summary !== null
                ? ['employee_count' => $payrollRun->frozen_summary['employee_count'] ?? null] : null,
        ]);
    }

    public function store(StorePayrollRunRequest $request, PayrollRunReadiness $readiness): RedirectResponse
    {
        $company = Company::current();
        /** @var array{payroll_group_id: int, payroll_period_id: int, source_cutoff_period_id?: int|null, source_cutoff_revision?: string|null, run_type: string, original_run_id?: int|null, pay_date?: string|null, reason?: string|null} $input */
        $input = $request->validated();

        try {
            $record = DB::transaction(function () use ($company, $input, $readiness): PayrollRun {
                $group = $this->groups($company)->lockForUpdate()->findOrFail($input['payroll_group_id']);
                $period = $group->periods()->lockForUpdate()->findOrFail($input['payroll_period_id']);
                if (isset($input['source_cutoff_period_id'])) {
                    abort_unless($period->id === (int) $input['source_cutoff_period_id'], 404);
                }

                $cutoff = $readiness->cutoffRevision($period);
                if (isset($input['source_cutoff_revision']) && $input['source_cutoff_revision'] !== $cutoff) {
                    throw ValidationException::withMessages(['source_cutoff_revision' => 'The selected cutoff revision is unavailable for this period.']);
                }

                $regular = $input['run_type'] === PayrollRun::Regular;
                if ($regular && $this->runs($company)->where('payroll_group_id', $group->id)
                    ->where('payroll_period_id', $period->id)->where('run_type', PayrollRun::Regular)->exists()) {
                    throw ValidationException::withMessages(['payroll_period_id' => 'This period already has a regular payroll run.']);
                }

                $original = isset($input['original_run_id']) ? $this->runs($company)->where('payroll_group_id', $group->id)
                    ->where('payroll_period_id', $period->id)->where('run_type', PayrollRun::Regular)->findOrFail($input['original_run_id']) : null;
                $calendarPayDate = $period->pay_date->toDateString();
                $payDate = $input['pay_date'] ?? $calendarPayDate;
                if ($payDate < $period->cutoff_end->toDateString() || ($regular && $payDate !== $calendarPayDate)) {
                    throw ValidationException::withMessages(['pay_date' => $regular
                        ? 'Use the pay date from the selected payroll calendar.'
                        : 'The pay date must be on or after the cutoff ends.']);
                }

                $run = new PayrollRun;
                $run->company_id = $company->id;
                $run->payroll_group_id = $group->id;
                $run->payroll_period_id = $period->id;
                $run->original_run_id = $original?->id;
                $run->run_type = $input['run_type'];
                $run->setAttribute('pay_date', $payDate);
                $run->reason = $input['reason'] ?? null;
                $run->source_cutoff_revision = $cutoff;
                $run->save();
                ActivityLogger::record('hr.payroll.run.created', $run, 'Draft payroll run created.');

                return $run;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['payroll_period_id' => 'This period already has a regular payroll run.']);
        }

        Inertia::flash('message', 'Draft payroll run created.');

        return Gate::allows('hr.payroll.runs.view')
            ? to_route('hr.payroll-runs.show', $record)
            : to_route('hr.payroll-runs.create', ['group' => $record->payroll_group_id]);
    }

    public function refreshInputs(Request $request, PayrollRun $payrollRun, PayrollRunReadiness $readiness): RedirectResponse
    {
        $company = Company::current();
        abort_unless($payrollRun->company_id === $company->id, 404);
        $revision = $request->validate(['revision' => ['required', 'integer', 'min:1']])['revision'];

        DB::transaction(function () use ($company, $payrollRun, $revision, $readiness): void {
            $group = $this->groups($company)->lockForUpdate()->findOrFail($payrollRun->payroll_group_id);
            $period = $group->periods()->lockForUpdate()->findOrFail($payrollRun->payroll_period_id);
            $record = $this->runs($company)->lockForUpdate()->findOrFail($payrollRun->id);

            if ($record->state !== PayrollRun::Draft || $record->revision !== (int) $revision) {
                throw ValidationException::withMessages(['revision' => 'This draft changed. Reload the run before refreshing its inputs.']);
            }

            if ($record->run_type === PayrollRun::Regular) {
                $record->pay_date = $period->pay_date;
            }
            $record->source_cutoff_revision = $readiness->cutoffRevision($period);
            if ($record->isDirty()) {
                $record->revision++;
                $record->save();
                ActivityLogger::record('hr.payroll.run.inputs_refreshed', $record, 'Draft payroll run inputs refreshed.');
            }
        }, attempts: 3);

        Inertia::flash('message', 'Draft payroll inputs refreshed.');

        return Gate::allows('hr.payroll.runs.view')
            ? to_route('hr.payroll-runs.show', $payrollRun)
            : to_route('hr.payroll-runs.create', ['group' => $payrollRun->payroll_group_id]);
    }

    /** @return Builder<PayrollRun> */
    private function runs(Company $company): Builder
    {
        return PayrollRun::query()->where('company_id', $company->id)
            ->whereHas('group', fn ($group) => $group->where('company_id', $company->id))
            ->whereHas('period', fn ($period) => $period->whereColumn('payroll_periods.payroll_group_id', 'payroll_runs.payroll_group_id'));
    }

    /** @return Builder<PayrollGroup> */
    private function groups(Company $company): Builder
    {
        return PayrollGroup::query()->where('company_id', $company->id);
    }

    /** @return array<string, mixed> */
    private function serialize(PayrollRun $run): array
    {
        return [
            ...$run->only(['id', 'payroll_group_id', 'payroll_period_id', 'run_type', 'revision', 'state']),
            'group' => $run->group->only(['code', 'name']),
            'cutoff_start' => $run->period->cutoff_start->toDateString(),
            'cutoff_end' => $run->period->cutoff_end->toDateString(),
            'pay_date' => $run->pay_date->toDateString(),
        ];
    }
}
