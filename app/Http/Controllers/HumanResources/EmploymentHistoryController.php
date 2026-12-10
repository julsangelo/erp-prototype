<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveEmployeeCompensationRequest;
use App\Http\Requests\HumanResources\SaveEmploymentAssignmentRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeCompensation;
use App\Support\EmploymentHistory;
use App\Support\PayrollPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class EmploymentHistoryController extends Controller
{
    public function __construct(private EmploymentHistory $history) {}

    public function createAssignment(Request $request, Employee $employeeRecord): Response
    {
        $company = Company::current();
        abort_if($employeeRecord->company_id !== $company->id, 404);

        $date = $this->asOf($request);
        $current = $this->history->assignmentAt($employeeRecord, $date);
        $options = $this->history->assignmentLabels($company);
        unset($options['manager_id'][$employeeRecord->id]);

        return Inertia::render('hr/employment-assignment', [
            'record' => $this->identity($employeeRecord),
            'asOf' => $date,
            'current' => $this->history->assignmentValues($employeeRecord, $current),
            'assignmentVersion' => $this->history->assignmentVersion($employeeRecord, $current, $date),
            'options' => $options,
            'affectedPeriods' => $request->session()->get("employment_affected_periods.{$employeeRecord->id}", []),
        ]);
    }

    public function storeAssignment(SaveEmploymentAssignmentRequest $request, Employee $employeeRecord): RedirectResponse
    {
        $periods = $this->history->recordAssignment(Company::current(), $employeeRecord, $request->user()->id, $request->validated());
        Inertia::flash('message', 'Employment assignment recorded.');

        return to_route('hr.employees.assignments.create', [
            'employeeRecord' => $employeeRecord,
            'as_of' => $request->validated('effective_from'),
        ])->with("employment_affected_periods.{$employeeRecord->id}", $periods);
    }

    public function compensationIndex(): Response
    {
        $this->authorizeCompensationAccess();

        return Inertia::render('hr/compensation-directory', [
            'employees' => Employee::query()->forCompany(Company::current())->orderBy('legal_name')->orderBy('id')
                ->paginate(20, ['id', 'employee_number', 'legal_name', 'display_name'])->through($this->identity(...)),
        ]);
    }

    public function compensation(Request $request, Employee $employeeRecord): Response
    {
        $this->authorizeCompensationAccess();
        abort_if($employeeRecord->company_id !== Company::current()->id, 404);
        $date = $this->asOf($request);

        Inertia::encryptHistory();
        $props = [
            'record' => $this->identity($employeeRecord),
            'asOf' => $date,
            'affectedPeriods' => Gate::allows('hr.payroll.compensation.manage')
                ? $request->session()->get("compensation_affected_periods.{$employeeRecord->id}", [])
                : [],
            'payBases' => PayrollPolicy::PAY_BASES,
        ];
        if (Gate::allows('hr.payroll.compensation.view')) {
            $history = $employeeRecord->compensations()->orderByDesc('effective_from')->get();
            $props['currentId'] = $history->first(fn (EmployeeCompensation $row): bool => $row->effective_from <= $date)?->id;
            $props['history'] = $history->map(
                fn (EmployeeCompensation $row): array => [
                    'id' => $row->id,
                    'effective_from' => $row->effective_from,
                    'pay_basis' => $row->pay_basis,
                    'basic_rate' => $row->basicRate(),
                    'currency' => $row->currency,
                    'change_reason' => $row->change_reason,
                    'created_by' => $row->created_by,
                    'recorded_at' => $row->created_at?->toIso8601String(),
                ],
            );
        }

        return Inertia::render('hr/employee-compensation', $props);
    }

    public function storeCompensation(SaveEmployeeCompensationRequest $request, Employee $employeeRecord): RedirectResponse
    {
        $periods = $this->history->recordCompensation(Company::current(), $employeeRecord, $request->user()->id, $request->validated());
        Inertia::flash('message', 'Compensation revision recorded.');

        return to_route('hr.employees.compensation.show', [
            'employeeRecord' => $employeeRecord,
            'as_of' => $request->validated('effective_from'),
        ])->with("compensation_affected_periods.{$employeeRecord->id}", $periods);
    }

    private function authorizeCompensationAccess(): void
    {
        abort_unless(Gate::any(['hr.payroll.compensation.view', 'hr.payroll.compensation.manage']), 403);
    }

    private function asOf(Request $request): string
    {
        return $request->validate(['as_of' => ['sometimes', 'required', 'date_format:Y-m-d']])['as_of'] ?? today()->toDateString();
    }

    /** @return array{id: int, employee_number: string, name: string} */
    private function identity(Employee $employee): array
    {
        return [
            'id' => $employee->id,
            'employee_number' => $employee->employee_number,
            'name' => $employee->display_name ?? $employee->legal_name,
        ];
    }
}
