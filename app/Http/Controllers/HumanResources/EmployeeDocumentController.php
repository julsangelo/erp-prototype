<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Support\EmployeeDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentController extends Controller
{
    public function __construct(private EmployeeDocuments $documents) {}

    public function store(Request $request, Employee $employeeRecord): RedirectResponse
    {
        abort_if($employeeRecord->company_id !== Company::current()->id, 404);
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(EmployeeDocument::CATEGORIES))],
            ...$this->documentRules(),
        ]);

        $document = new EmployeeDocument;
        $document->category = $data['category'];
        $this->save($request, $employeeRecord, $document);

        return $this->saved($employeeRecord);
    }

    public function update(Request $request, Employee $employeeRecord, string $employeeDocument): RedirectResponse
    {
        $document = $this->findDocument($employeeRecord, $employeeDocument);
        $request->validate($this->documentRules());
        $this->save($request, $employeeRecord, $document);

        return $this->saved($employeeRecord);
    }

    public function download(Employee $employeeRecord, string $employeeDocument): StreamedResponse
    {
        return $this->documents->download($employeeRecord, $this->findDocument($employeeRecord, $employeeDocument));
    }

    private function findDocument(Employee $employee, string $documentId): EmployeeDocument
    {
        abort_if($employee->company_id !== Company::current()->id, 404);

        return EmployeeDocument::query()->where('employee_id', $employee->id)->findOrFail($documentId);
    }

    /** @return array<string, list<string>> */
    private function documentRules(): array
    {
        $mimeTypes = implode(',', array_keys(EmployeeDocuments::EXTENSIONS));
        $extensions = implode(',', array_merge(...array_values(EmployeeDocuments::EXTENSIONS)));

        return [
            'is_required' => ['required', 'boolean'],
            'file' => ['nullable', 'file', 'max:'.EmployeeDocuments::MAX_KILOBYTES, 'mimetypes:'.$mimeTypes, 'extensions:'.$extensions],
        ];
    }

    private function save(Request $request, Employee $employee, EmployeeDocument $document): void
    {
        $file = $request->file('file');
        $this->documents->save($employee, $document, $request->boolean('is_required'), $file instanceof UploadedFile ? $file : null);
    }

    private function saved(Employee $employee): RedirectResponse
    {
        Inertia::flash('message', 'Document checklist saved.');

        return to_route('hr.employees.private.show', $employee);
    }
}
