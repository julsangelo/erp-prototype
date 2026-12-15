<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Support\ActivityLogger;
use App\Support\EmployeeSensitiveRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class EmployeeSensitiveRecordController extends Controller
{
    public function __construct(private EmployeeSensitiveRecords $records) {}

    public function showPrivate(Employee $employeeRecord): Response
    {
        abort_unless(Gate::any(['hr.employees.private.view', 'hr.employees.private.manage']), 403);

        return $this->show($employeeRecord, EmployeeSensitiveRecords::PRIVATE_DETAILS, Gate::allows('hr.employees.private.view'));
    }

    public function showPayroll(Employee $employeeRecord): Response
    {
        abort_unless(Gate::any(['hr.payroll.employee_details.view', 'hr.payroll.employee_details.manage']), 403);

        return $this->show($employeeRecord, EmployeeSensitiveRecords::PAYROLL_DETAILS, Gate::allows('hr.payroll.employee_details.view'));
    }

    public function revealPrivate(Employee $employeeRecord): JsonResponse
    {
        return $this->reveal($employeeRecord, EmployeeSensitiveRecords::PRIVATE_DETAILS);
    }

    public function revealPayroll(Employee $employeeRecord): JsonResponse
    {
        return $this->reveal($employeeRecord, EmployeeSensitiveRecords::PAYROLL_DETAILS);
    }

    public function updatePrivate(Request $request, Employee $employeeRecord): RedirectResponse
    {
        $this->update($request, $employeeRecord, EmployeeSensitiveRecords::PRIVATE_DETAILS);

        return to_route('hr.employees.private.show', $employeeRecord);
    }

    public function updatePayroll(Request $request, Employee $employeeRecord): RedirectResponse
    {
        $this->update($request, $employeeRecord, EmployeeSensitiveRecords::PAYROLL_DETAILS);

        return to_route('hr.employees.payroll-details.show', $employeeRecord);
    }

    private function show(Employee $employee, string $section, bool $canView): Response
    {
        abort_if($employee->company_id !== Company::current()->id, 404);
        Inertia::encryptHistory();

        $props = [
            'record' => $employee->only(['id', 'employee_number', 'legal_name', 'display_name']),
            'section' => $section,
            'labels' => EmployeeSensitiveRecords::FIELDS[$section],
        ];

        if ($canView) {
            $props['summary'] = $this->records->summary($employee, $section);
        }

        if ($section === EmployeeSensitiveRecords::PRIVATE_DETAILS) {
            $props['categories'] = EmployeeDocument::CATEGORIES;
        }

        if ($canView && $section === EmployeeSensitiveRecords::PRIVATE_DETAILS) {
            $props['documents'] = EmployeeDocument::query()->where('employee_id', $employee->id)->orderBy('id')
                ->get(['id', 'category', 'is_required', 'received_at', 'mime_type', 'size_bytes'])
                ->map(fn (EmployeeDocument $document): array => [
                    'id' => $document->id,
                    'category' => $document->category,
                    'is_required' => $document->is_required,
                    'received_on' => $document->received_at?->toDateString(),
                    'mime_type' => $document->mime_type,
                    'size_bytes' => $document->size_bytes,
                ]);
        }

        return Inertia::render('hr/employee-sensitive-record', $props);
    }

    private function reveal(Employee $employee, string $section): JsonResponse
    {
        abort_if($employee->company_id !== Company::current()->id, 404);
        $details = $this->records->details($employee, $section);
        [$event, $description] = $section === EmployeeSensitiveRecords::PRIVATE_DETAILS
            ? ['hr.employee.private_revealed', 'Private employee details revealed.']
            : ['payroll.employee.details_revealed', 'Payroll employee details revealed.'];
        ActivityLogger::record($event, $employee, $description);

        return response()->json($details);
    }

    private function update(Request $request, Employee $employee, string $section): void
    {
        abort_if($employee->company_id !== Company::current()->id, 404);
        $rules = [];
        foreach (array_keys(EmployeeSensitiveRecords::FIELDS[$section]) as $field) {
            $limit = match ($field) {
                'home_address' => 500,
                'tin', 'sss', 'philhealth', 'pag_ibig', 'emergency_contact_phone', 'bank_account_number' => 64,
                default => 255,
            };
            $rules[$field] = ['sometimes', 'nullable', 'string', 'max:'.$limit];
        }

        $changes = $request->validate($rules, [], EmployeeSensitiveRecords::FIELDS[$section]);
        $this->records->save($employee, $section, $changes);
        Inertia::flash('message', 'Employee details saved.');
    }
}
