<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\SaveEmployeeRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentClassification;
use App\Models\JobPosition;
use App\Models\PayrollGroup;
use App\Models\User;
use App\Models\Worksite;
use App\Purchasing\Enums\RecordStatus;
use App\Support\EmployeeRecords;
use App\Support\PayrollPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeController extends Controller
{
    public function __construct(private EmployeeRecords $records) {}

    public function index(Request $request): Response
    {
        $company = Company::current();
        $search = $request->query('search');
        $status = $request->query('status');
        $departmentId = $this->filterId($request->query('department_id'));
        $worksiteId = $this->filterId($request->query('worksite_id'));
        $departments = Department::query()->where('company_id', $company->id)->orderBy('name')->get(['id', 'name']);
        $worksites = Worksite::query()->where('company_id', $company->id)->orderBy('name')->get(['id', 'name']);
        abort_if($departmentId !== null && ! $departments->contains('id', $departmentId), 404);
        abort_if($worksiteId !== null && ! $worksites->contains('id', $worksiteId), 404);

        $filters = [
            'search' => is_string($search) ? mb_substr(trim($search), 0, 100) : '',
            'status' => in_array($status, [Employee::DRAFT, Employee::ACTIVE, Employee::INACTIVE], true) ? $status : 'all',
            'department_id' => $departmentId,
            'worksite_id' => $worksiteId,
        ];
        $pattern = '%'.$filters['search'].'%';
        $employees = Employee::query()->forCompany($company)
            ->select(['id', 'employee_number', 'legal_name', 'display_name', 'work_email', 'status', 'department_id', 'worksite_id', 'job_position_id'])
            ->with($this->directoryRelations($company))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(
                fn (Builder $match) => $match->whereLike('legal_name', $pattern)
                    ->orWhereLike('display_name', $pattern)
                    ->orWhereLike('employee_number', $pattern)
                    ->orWhereLike('work_email', $pattern),
            ))
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($departmentId, fn (Builder $query) => $query->where('department_id', $departmentId))
            ->when($worksiteId, fn (Builder $query) => $query->where('worksite_id', $worksiteId))
            ->orderBy('legal_name')->orderBy('id')->paginate(20)->appends($filters);

        return Inertia::render('hr/employees', [
            'employees' => $employees->through($this->directoryRow(...)),
            'filters' => $filters,
            'departments' => $departments,
            'worksites' => $worksites,
        ]);
    }

    public function show(Employee $employeeRecord): Response
    {
        $company = Company::current();
        abort_if($employeeRecord->company_id !== $company->id, 404);

        $employeeRecord->load([
            ...$this->directoryRelations($company),
            'employmentClassification' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'name'),
        ]);

        return Inertia::render('hr/employee-profile', [
            'record' => [
                ...$this->directoryRow($employeeRecord),
                'work_phone' => $employeeRecord->work_phone,
                'hire_date' => $employeeRecord->hire_date?->toDateString(),
                'classification' => $employeeRecord->employmentClassification?->name,
            ],
        ]);
    }

    public function create(): Response
    {
        return $this->form(Company::current(), null);
    }

    public function edit(Employee $employeeRecord): Response
    {
        $company = Company::current();
        abort_if($employeeRecord->company_id !== $company->id, 404);

        return $this->form($company, $employeeRecord);
    }

    public function store(SaveEmployeeRequest $request): RedirectResponse
    {
        $employee = $this->records->create(Company::current(), $request->validated());

        return $this->saved($employee, 'Employee draft created.');
    }

    public function update(SaveEmployeeRequest $request, Employee $employeeRecord): RedirectResponse
    {
        $this->records->update(Company::current(), $employeeRecord, $request->validated());

        return $this->saved($employeeRecord, 'Employee record saved.');
    }

    public function activate(Employee $employeeRecord): RedirectResponse
    {
        $this->records->activate(Company::current(), $employeeRecord);

        return $this->saved($employeeRecord, 'Employee activated.');
    }

    public function deactivate(Employee $employeeRecord): RedirectResponse
    {
        $this->records->deactivate(Company::current(), $employeeRecord);

        return $this->saved($employeeRecord, 'Employee marked inactive.');
    }

    private function filterId(mixed $value): ?int
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    /** @return array<string, \Closure> */
    private function directoryRelations(Company $company): array
    {
        return [
            'department' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'name'),
            'worksite' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'name'),
            'jobPosition' => fn ($query) => $query->where('company_id', $company->id)->select('id', 'title'),
        ];
    }

    /** @return array{id: int, employee_number: string, legal_name: string, display_name: ?string, work_email: ?string, status: string, department: ?string, worksite: ?string, position: ?string} */
    private function directoryRow(Employee $employee): array
    {
        return [
            'id' => $employee->id,
            'employee_number' => $employee->employee_number,
            'legal_name' => $employee->legal_name,
            'display_name' => $employee->display_name,
            'work_email' => $employee->work_email,
            'status' => $employee->status,
            'department' => $employee->department?->name,
            'worksite' => $employee->worksite?->name,
            'position' => $employee->jobPosition?->title,
        ];
    }

    private function form(Company $company, ?Employee $employee): Response
    {
        $linkedUsers = Employee::query()->forCompany($company)->whereNotNull('user_id')->select('user_id');
        if ($employee !== null) {
            $linkedUsers->whereKeyNot($employee->id);
        }

        return Inertia::render('hr/employee-form', [
            'record' => $employee === null ? null : [
                ...$employee->only([
                    'id', 'employee_number', 'legal_name', 'display_name', 'work_email', 'work_phone', 'status',
                    'user_id', 'department_id', 'worksite_id', 'job_position_id', 'employment_classification_id',
                    'pay_basis', 'payroll_group_id',
                ]),
                'hire_date' => $employee->hire_date?->toDateString(),
            ],
            'departments' => (object) Department::query()->where('company_id', $company->id)->orderBy('name')->get(['id', 'name', 'status'])
                ->mapWithKeys(fn (Department $record): array => [$record->id => $record->name.($record->status === RecordStatus::Active ? '' : ' (archived)')])->all(),
            'worksites' => (object) Worksite::query()->where('company_id', $company->id)->orderBy('name')->get(['id', 'name', 'is_active'])
                ->mapWithKeys(fn (Worksite $record): array => [$record->id => $record->name.($record->is_active ? '' : ' (inactive)')])->all(),
            'positions' => (object) JobPosition::query()->where('company_id', $company->id)
                ->whereHas('department', fn (Builder $query) => $query->where('company_id', $company->id))
                ->with('department:id,name')->orderBy('title')->get(['id', 'title', 'department_id', 'is_active'])
                ->mapWithKeys(fn (JobPosition $record): array => [
                    $record->id => $record->title.' · '.$record->department->name.($record->is_active ? '' : ' (inactive)'),
                ])->all(),
            'classifications' => (object) EmploymentClassification::query()->where('company_id', $company->id)->orderBy('name')->get(['id', 'name', 'is_active'])
                ->mapWithKeys(fn (EmploymentClassification $record): array => [$record->id => $record->name.($record->is_active ? '' : ' (inactive)')])->all(),
            'payrollGroups' => (object) PayrollGroup::query()->where('company_id', $company->id)->orderBy('name')->pluck('name', 'id')->all(),
            'payBases' => PayrollPolicy::PAY_BASES,
            'accounts' => (object) User::query()->whereNotIn('id', $linkedUsers->toBase())->orderBy('name')->get(['id', 'name', 'email'])
                ->mapWithKeys(fn (User $user): array => [$user->id => "{$user->name} ({$user->email})"])->all(),
        ]);
    }

    private function saved(Employee $employee, string $message): RedirectResponse
    {
        Inertia::flash('message', $message);

        return to_route(Gate::allows('hr.employees.view') ? 'hr.employees.show' : 'hr.employees.edit', $employee);
    }
}
