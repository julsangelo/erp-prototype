<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class EmployeeDocuments
{
    public const string DISK = 'employee-documents';

    public const int MAX_KILOBYTES = 10240;

    public const array EXTENSIONS = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
    ];

    public function save(Employee $employee, EmployeeDocument $document, bool $required, ?UploadedFile $file): void
    {
        $storedName = null;

        try {
            DB::transaction(function () use ($employee, $document, $required, $file, &$storedName): void {
                $document = $document->exists
                    ? EmployeeDocument::query()->where('employee_id', $employee->id)->whereKey($document->id)->lockForUpdate()->firstOrFail()
                    : $document;
                $document->employee_id = $employee->id;
                $document->is_required = $required;

                if ($file !== null) {
                    if ($document->received_at !== null) {
                        throw ValidationException::withMessages(['file' => 'This checklist item already has a document.']);
                    }

                    $mime = $file->getMimeType();
                    $extensions = self::EXTENSIONS[$mime] ?? [];
                    if (! in_array(strtolower($file->getClientOriginalExtension()), $extensions, true)) {
                        throw ValidationException::withMessages(['file' => 'The file extension must match the detected file type.']);
                    }

                    $storedName = Str::uuid()->toString().'.'.$extensions[0];
                    $stored = Storage::disk(self::DISK)->putFileAs($this->directory($employee), $file, $storedName, 'private');
                    abort_if($stored === false, 503, 'The document could not be stored.');

                    $document->storage_name = $storedName;
                    $document->mime_type = $mime;
                    $document->size_bytes = (int) $file->getSize();
                    $document->received_at = now()->toImmutable();
                }

                if ($document->isDirty()) {
                    $event = match (true) {
                        $storedName !== null => 'hr.employee.document_received',
                        ! $document->exists => 'hr.employee.document_added',
                        default => 'hr.employee.document_updated',
                    };
                    $document->save();
                    ActivityLogger::record($event, $employee, 'Employee document checklist updated.');
                }
            });
        } catch (Throwable $exception) {
            if ($storedName !== null) {
                Storage::disk(self::DISK)->delete($this->directory($employee).'/'.$storedName);
            }

            throw $exception;
        }
    }

    public function download(Employee $employee, EmployeeDocument $document): StreamedResponse
    {
        $name = $document->storage_name;
        abort_unless(
            $document->received_at !== null && $name !== null
            && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\.(?:pdf|jpg|png)\z/', $name) === 1,
            404,
        );

        $storage = Storage::disk(self::DISK);
        $path = $this->directory($employee).'/'.$name;
        abort_unless($storage->exists($path), 404);

        $response = $storage->download($path, "employee-document-{$document->id}.".pathinfo($name, PATHINFO_EXTENSION), [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        ActivityLogger::record('hr.employee.document_downloaded', $employee, 'Employee document download requested.');

        return $response;
    }

    private function directory(Employee $employee): string
    {
        return "{$employee->company_id}/{$employee->id}";
    }
}
