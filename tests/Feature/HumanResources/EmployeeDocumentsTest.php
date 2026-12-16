<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\User;
use App\Support\EmployeeDocuments;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeDocumentsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PDF = "%PDF-1.4\nEmployee document bytes\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_hr_tracks_a_required_item_uploads_it_and_downloads_an_attachment_with_safe_metadata(): void
    {
        $disk = Storage::fake(EmployeeDocuments::DISK);
        $this->assertSame('private', config('filesystems.disks.'.EmployeeDocuments::DISK.'.visibility'));
        $employee = Employee::factory()->create();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());

        $this->post(route('hr.employees.private.documents.store', $employee), [
            'category' => 'medical',
            'is_required' => '1',
            'storage_name' => 'forged.pdf',
            'employee_id' => Employee::factory()->create()->id,
        ])->assertRedirectToRoute('hr.employees.private.show', $employee)->assertSessionHasNoErrors();

        $document = EmployeeDocument::query()->sole();
        $this->assertSame($employee->id, $document->employee_id);
        $this->assertSame('medical', $document->category);
        $this->assertTrue($document->is_required);
        $this->assertNull($document->received_at);
        $this->assertNull($document->storage_name);
        $this->assertSame([], $disk->allFiles());

        $originalName = '../../medical-original.pdf';
        $this->post(route('hr.employees.private.documents.update', [
            $employee, $document, '_method' => 'PATCH',
        ]), [
            'is_required' => '1',
            'file' => UploadedFile::fake()->createWithContent($originalName, self::PDF),
        ])->assertRedirectToRoute('hr.employees.private.show', $employee)->assertSessionHasNoErrors();

        $document->refresh();
        $this->assertNotNull($document->received_at);
        $this->assertSame('application/pdf', $document->mime_type);
        $this->assertSame(strlen(self::PDF), $document->size_bytes);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.pdf$/', $document->storage_name);
        $path = "{$employee->company_id}/{$employee->id}/{$document->storage_name}";
        $disk->assertExists($path);
        // Windows does not preserve POSIX visibility bits on the fake local disk.
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertSame('private', $disk->getVisibility($path));
        }
        $this->assertSame([$path], $disk->allFiles());

        $this->get(route('hr.employees.private.show', $employee))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('documents.0.category', 'medical')
                ->where('documents.0.is_required', true)
                ->where('documents.0.received_on', $document->received_at->toDateString())
                ->where('documents.0.mime_type', 'application/pdf')
                ->missing('documents.0.storage_name'))
            ->assertDontSee('medical-original.pdf')->assertDontSee($document->storage_name)->assertDontSee('Employee document bytes');

        $response = $this->get(route('hr.employees.private.documents.download', [$employee, $document]))
            ->assertOk()->assertDownload("employee-document-{$document->id}.pdf")
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame(self::PDF, $response->streamedContent());
        $this->assertDatabaseHas('activity_log', [
            'event' => 'hr.employee.document_received',
            'subject_type' => null,
            'subject_id' => null,
            'properties' => null,
        ]);
    }

    /** @return array<string, array{string, string, int|null}> */
    public static function invalidFiles(): array
    {
        return [
            'unapproved extension' => ['document.html', self::PDF, null],
            'unapproved mime' => ['document.pdf', '<html>HTML document</html>', null],
            'mismatched allowed extension' => ['document.jpg', self::PDF, null],
            'oversize' => ['document.pdf', self::PDF, 10241],
        ];
    }

    #[DataProvider('invalidFiles')]
    public function test_invalid_uploads_are_rejected_without_creating_rows_or_files(string $name, string $contents, ?int $kilobytes): void
    {
        $disk = Storage::fake(EmployeeDocuments::DISK);
        $employee = Employee::factory()->create();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $file = UploadedFile::fake()->createWithContent($name, $contents);
        $upload = $kilobytes === null
            ? new UploadedFile($file->getPathname(), $name, 'application/pdf', null, true)
            : $file->size($kilobytes);

        $this->post(route('hr.employees.private.documents.store', $employee), [
            'category' => 'employment',
            'is_required' => '0',
            'file' => $upload,
        ])->assertSessionHasErrors('file');

        $this->assertDatabaseMissing('employee_documents', ['employee_id' => $employee->id]);
        $this->assertSame([], $disk->allFiles());
    }

    public function test_payroll_cannot_download_or_write_employee_documents(): void
    {
        $employee = Employee::factory()->create();
        $document = EmployeeDocument::factory()->create(['employee_id' => $employee->id, 'category' => 'disciplinary']);
        $this->actingAs(User::factory()->withRole('payroll_officer')->create());

        $this->get(route('hr.employees.private.documents.download', [$employee, $document]))->assertForbidden();
        $this->post(route('hr.employees.private.documents.store', $employee))->assertForbidden();
        $this->patch(route('hr.employees.private.documents.update', [$employee, $document]))->assertForbidden();
    }

    public function test_document_access_requires_both_the_current_company_and_the_correct_employee(): void
    {
        $employee = Employee::factory()->create();
        $foreignEmployee = Employee::factory()->create([
            'company_id' => Company::create(['name' => 'Other company'])->id,
        ]);
        $foreignDocument = EmployeeDocument::factory()->create(['employee_id' => $foreignEmployee->id]);
        $otherDocument = EmployeeDocument::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $this->post(route('hr.employees.private.documents.store', $foreignEmployee))->assertNotFound();
        foreach ([[$foreignEmployee, $foreignDocument], [$employee, $foreignDocument], [$employee, $otherDocument]] as $parameters) {
            $this->get(route('hr.employees.private.documents.download', $parameters))->assertNotFound();
            $this->patch(route('hr.employees.private.documents.update', $parameters), ['is_required' => '0'])->assertNotFound();
        }
        $this->assertTrue($foreignDocument->refresh()->is_required);
        $this->assertTrue($otherDocument->refresh()->is_required);
    }

    public function test_pending_documents_and_forged_storage_paths_cannot_be_downloaded(): void
    {
        $disk = Storage::fake(EmployeeDocuments::DISK);
        $employee = Employee::factory()->create();
        $document = EmployeeDocument::factory()->create(['employee_id' => $employee->id]);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('hr.employees.private.documents.download', [$employee, $document]))->assertNotFound();

        $disk->put('unrelated.pdf', 'Unrelated file marker');
        $document->forceFill([
            'received_at' => now(),
            'storage_name' => '../../unrelated.pdf',
            'mime_type' => 'application/pdf',
        ])->save();

        $this->get(route('hr.employees.private.documents.download', [$employee, $document]))
            ->assertNotFound()->assertDontSee('Unrelated file marker');
    }

    public function test_received_files_cannot_be_overwritten_and_requirement_can_be_changed(): void
    {
        $disk = Storage::fake(EmployeeDocuments::DISK);
        $employee = Employee::factory()->create();
        $this->actingAs(User::factory()->withRole('hr_officer')->create());

        $this->post(route('hr.employees.private.documents.store', $employee), [
            'category' => 'employment',
            'is_required' => '1',
            'file' => UploadedFile::fake()->createWithContent('first.pdf', self::PDF),
        ])->assertSessionHasNoErrors();
        $document = EmployeeDocument::query()->sole();
        $route = route('hr.employees.private.documents.update', [$employee, $document]);

        $this->patch($route, [
            'is_required' => '0',
            'file' => UploadedFile::fake()->createWithContent('second.pdf', "%PDF-1.4\nReplacement"),
        ])->assertSessionHasErrors('file');
        $this->assertTrue($document->refresh()->is_required);

        $this->patch($route, ['is_required' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($document->refresh()->is_required);
        $path = "{$employee->company_id}/{$employee->id}/{$document->storage_name}";
        $this->assertSame([$path], $disk->allFiles());
        $this->assertSame(self::PDF, $disk->get($path));
    }
}
