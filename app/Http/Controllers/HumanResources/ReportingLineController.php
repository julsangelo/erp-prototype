<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Support\EmploymentHistory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReportingLineController extends Controller
{
    public function __construct(private EmploymentHistory $history) {}

    public function index(Request $request): Response
    {
        $date = $request->validate(['as_of' => ['sometimes', 'required', 'date_format:Y-m-d']])['as_of'] ?? today()->toDateString();

        return $this->reportingLines(Company::current(), $date);
    }

    public function team(Request $request): Response
    {
        return $this->reportingLines(Company::current(), today()->toDateString(), $request->user()->id);
    }

    private function reportingLines(Company $company, string $date, ?int $userId = null): Response
    {
        $teamOnly = $userId !== null;
        $query = $teamOnly ? $this->history->teamRosterAt($company, $date, $userId) : $this->history->rosterAt($company, $date);
        $employees = $query
            ->select([
                'employees.id', 'employees.employee_number', 'employees.legal_name',
                'employees.display_name', 'employees.status', 'assignment.manager_id',
            ])
            ->selectRaw($this->history->rosterField('department_id').' AS department_id')
            ->selectRaw($this->history->rosterField('job_position_id').' AS job_position_id')
            ->with([
                'department' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'name'),
                'jobPosition' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'title'),
            ])
            ->orderBy('employees.legal_name')->orderBy('employees.id')->get();

        if ($teamOnly) {
            abort_if($employees->isEmpty(), 404);
            Inertia::encryptHistory();
        }

        $names = $employees->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->display_name ?? $employee->legal_name]);

        return Inertia::render('hr/reporting-lines', [
            'asOf' => $date,
            'teamOnly' => $teamOnly,
            'employees' => $employees->map(fn (Employee $employee): array => [
                'id' => $employee->id,
                'name' => $names[$employee->id],
                'employee_number' => $employee->employee_number,
                'department' => $employee->department?->name,
                'position' => $employee->jobPosition?->title,
                'manager' => $names[$employee->manager_id ?? 0] ?? null,
                'status' => $employee->status,
            ]),
        ]);
    }
}
