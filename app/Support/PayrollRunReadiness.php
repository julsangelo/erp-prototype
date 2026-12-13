<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSensitiveRecord;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-type Issue array{target: string, message: string, employee_id?: int, date?: string}
 * @phpstan-type Snapshot array{revision: string, days: list<array{employee_id: int, work_date: string}>}
 */
final readonly class PayrollRunReadiness
{
    public function __construct(private Timekeeping $timekeeping, private PayrollStatutoryRules $statutoryRules) {}

    public function cutoffRevision(PayrollPeriod $period): ?string
    {
        return $this->snapshot($period)['revision'] ?? null;
    }

    /** @return array{ready: bool, employee_count: int, issues: list<Issue>, cutoff_revision: string|null} */
    public function inspect(Company $company, PayrollRun $run): array
    {
        $group = $run->group;
        $period = $run->period;
        $snapshot = $this->snapshot($period);
        $issues = array_map(
            fn (string $message): array => ['target' => 'calendar', 'message' => $message],
            PayrollPolicy::missingRunInputs($group),
        );
        if ($run->pay_date->lt($period->cutoff_end) || ($run->run_type === PayrollRun::Regular && ! $run->pay_date->eq($period->pay_date))) {
            $issues[] = ['target' => 'calendar', 'message' => 'The draft pay date no longer matches the payroll calendar.'];
        }
        if ($snapshot === null) {
            $issues[] = ['target' => 'cutoff', 'message' => $period->locked_at === null
                ? 'Review and lock the timekeeping cutoff.'
                : 'The locked cutoff has no ready timekeeping snapshot.'];
        } elseif ($run->source_cutoff_revision !== $snapshot['revision']) {
            $issues[] = ['target' => 'cutoff', 'message' => $run->source_cutoff_revision === null
                ? 'Refresh the draft inputs to attach the locked cutoff snapshot.'
                : 'The source cutoff revision differs from the locked snapshot.'];
        }

        $datesByEmployee = [];
        if ($snapshot === null) {
            foreach ($this->timekeeping->payrollDates($group, $period) as [$employee, $date]) {
                $datesByEmployee[$employee->id][] = $date;
            }
        } else {
            foreach ($snapshot['days'] as $day) {
                $datesByEmployee[$day['employee_id']][] = $day['work_date'];
            }
        }

        $employees = Employee::query()->forCompany($company)->whereKey(array_keys($datesByEmployee))
            ->with(['compensations' => fn ($query) => $query->where('effective_from', '<=', $period->cutoff_end->toDateString())->orderByDesc('effective_from')])
            ->orderBy('id')->get();
        if ($employees->isEmpty()) {
            $issues[] = ['target' => 'cutoff', 'message' => 'No employees are in scope for this payroll cutoff.'];
        } elseif ($employees->count() !== count($datesByEmployee)) {
            $issues[] = ['target' => 'cutoff', 'message' => 'One or more cutoff employees are unavailable in this company.'];
        }

        $identityRecords = EmployeeSensitiveRecord::query()->whereIn('employee_id', $employees->modelKeys())
            ->get(['employee_id', 'payroll_details'])->keyBy('employee_id');
        $canSeeCompensation = Gate::any(['hr.payroll.compensation.view', 'hr.payroll.compensation.manage']);
        $canSeeIdentity = Gate::any(['hr.payroll.employee_details.view', 'hr.payroll.employee_details.manage']);
        $compensationCount = $identityCount = 0;
        foreach ($employees as $employee) {
            $dates = array_values(array_unique($datesByEmployee[$employee->id]));
            sort($dates);
            $compensationIssues = $this->compensationIssues($employee, $dates, $group->currency, $group->pay_basis);
            if ($compensationIssues !== []) {
                $compensationCount++;
                if ($canSeeCompensation) {
                    array_push($issues, ...$compensationIssues);
                }
            }

            $identity = $identityRecords->get($employee->id)?->getAttribute('payroll_details') ?? [];
            $missing = [];
            foreach (['tin', ...array_keys(PayrollComponent::CONTRIBUTION_SCHEMES)] as $field) {
                if (blank($identity[$field] ?? null)) {
                    $missing[] = EmployeeSensitiveRecords::FIELDS[EmployeeSensitiveRecords::PAYROLL_DETAILS][$field];
                }
            }

            if ($missing !== []) {
                $identityCount++;
                if ($canSeeIdentity) {
                    $issues[] = ['target' => 'identity', 'employee_id' => $employee->id,
                        'message' => "Employee {$employee->employee_number} is missing ".implode(', ', $missing).'.'];
                }
            }
        }

        if (! $canSeeCompensation && $compensationCount > 0) {
            $issues[] = ['target' => 'compensation', 'message' => "Employees with unresolved compensation: {$compensationCount}."];
        }
        if (! $canSeeIdentity && $identityCount > 0) {
            $issues[] = ['target' => 'identity', 'message' => "Employees with missing payroll identity fields: {$identityCount}."];
        }

        array_push($issues, ...$this->componentIssues($company, $period, $run->pay_date->toDateString()));
        foreach ($this->statutoryRules->readinessIssues($company, $run) as $message) {
            $issues[] = ['target' => 'statutory_rules', 'message' => $message];
        }

        return ['ready' => $issues === [], 'employee_count' => $employees->count(), 'issues' => $issues, 'cutoff_revision' => $snapshot['revision'] ?? null];
    }

    /** @param list<string> $dates
     * @return list<Issue>
     */
    private function compensationIssues(Employee $employee, array $dates, string $currency, string $basis): array
    {
        $issues = [];
        foreach ($dates as $date) {
            $compensation = $employee->compensations->first(fn ($record): bool => $record->effective_from <= $date);
            $problem = match (true) {
                $compensation === null => 'has no effective compensation',
                $compensation->currency !== $currency => 'has compensation in a different currency',
                $compensation->pay_basis !== $basis => 'has compensation on a different pay basis',
                $compensation->basic_rate_units <= 0 => 'has a non-positive basic rate',
                default => null,
            };
            if ($problem !== null && ! isset($issues[$problem])) {
                $issues[$problem] = ['target' => 'compensation', 'employee_id' => $employee->id, 'date' => $date,
                    'message' => "Employee {$employee->employee_number} {$problem} on {$date}."];
            }
        }

        return array_values($issues);
    }

    /** @return list<Issue> */
    private function componentIssues(Company $company, PayrollPeriod $period, string $payDate): array
    {
        $start = $period->cutoff_start->toDateString();
        $end = $period->cutoff_end->toDateString();
        $components = PayrollComponent::query()->where('company_id', $company->id)->where('is_active', true)
            ->whereDate('effective_from', '<=', max($end, $payDate))
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $start))
            ->orderBy('code')->orderBy('effective_from')->get();
        $issues = [];

        foreach ($components as $component) {
            $contribution = in_array($component->category, PayrollComponent::CONTRIBUTION_CATEGORIES, true);
            $applies = $contribution ? $component->appliesOn($payDate) : $component->effective_from->toDateString() <= $end;
            if (! $applies) {
                continue;
            }
            if ($component->tax_treatment === 'unknown') {
                $issues[] = ['target' => 'components', 'message' => "{$component->code} ({$component->effective_from->toDateString()}) has unknown tax treatment."];
            }
            if ($component->contribution_treatment === 'unknown') {
                $issues[] = ['target' => 'components', 'message' => "{$component->code} ({$component->effective_from->toDateString()}) has unknown contribution-basis treatment."];
            }
        }

        $basic = $components->where('category', 'basic_pay');
        for ($day = $period->cutoff_start; $day->lte($period->cutoff_end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $count = $basic->filter(fn (PayrollComponent $component): bool => $component->appliesOn($date))->count();
            if ($count !== 1) {
                $issues[] = ['target' => 'components', 'message' => $count === 0
                    ? "No active basic pay definition covers {$date}."
                    : "Multiple active basic pay definitions cover {$date}."];
                break;
            }
        }

        foreach (PayrollComponent::CONTRIBUTION_SCHEMES as $scheme => $label) {
            foreach (PayrollComponent::CONTRIBUTION_CATEGORIES as $category) {
                $definitions = $components->where('category', $category)->where('contribution_scheme', $scheme)
                    ->filter(fn (PayrollComponent $component): bool => $component->appliesOn($payDate));
                if ($definitions->count() !== 1) {
                    $side = $category === 'employee_contribution' ? 'employee deduction' : 'employer liability';
                    $issues[] = ['target' => 'components', 'message' => $definitions->isEmpty()
                        ? "{$label} is missing an effective {$side} contribution component on {$payDate}."
                        : "{$label} has multiple effective {$side} contribution components on {$payDate}."];
                }
            }
        }

        return $issues;
    }

    /** @return Snapshot|null */
    private function snapshot(PayrollPeriod $period): ?array
    {
        $stored = $period->getAttribute('timekeeping_snapshot');
        if ($period->locked_at === null || ! is_string($stored)) {
            return null;
        }

        $snapshot = json_decode($stored, true);
        if (! is_array($snapshot) || ($snapshot['ready'] ?? false) !== true
            || ! is_string($snapshot['revision'] ?? null) || ! preg_match('/\A[a-f0-9]{64}\z/', $snapshot['revision'])
            || ! is_array($snapshot['days'] ?? null)) {
            return null;
        }

        $days = [];
        foreach ($snapshot['days'] as $day) {
            if (! is_array($day) || ! is_int($day['employee_id'] ?? null) || ! is_string($day['work_date'] ?? null)
                || $day['work_date'] < $period->cutoff_start->toDateString()
                || $day['work_date'] > $period->cutoff_end->toDateString()) {
                return null;
            }
            $days[] = ['employee_id' => $day['employee_id'], 'work_date' => $day['work_date']];
        }

        return ['revision' => $snapshot['revision'], 'days' => $days];
    }
}
