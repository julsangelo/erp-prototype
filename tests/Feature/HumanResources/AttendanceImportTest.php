<?php

namespace Tests\Feature\HumanResources;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\AttendanceFixtures;
use Tests\TestCase;

class AttendanceImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_preview_requires_acknowledgement_and_imports_only_the_reviewed_rows(): void
    {
        Storage::fake('local');
        $officer = User::factory()->withRole('hr_officer')->create();
        $employee = Employee::factory()->create();
        $foreign = Employee::factory()->create(['company_id' => Company::create(['name' => 'Other company'])->id]);
        $this->actingAs($officer);
        $good = "{$employee->employee_number},2027-01-11,2027-01-11T23:30:00+08:00,2027-01-12T01:00:00+08:00";
        $id = $this->preview([
            $good,
            $good,
            "{$employee->employee_number},2027-01-12,2027-01-12 09:00,",
            "{$foreign->employee_number},2027-01-12,2027-01-12 09:00,",
            'UNKNOWN,2027-01-12,2027-01-12 09:00,',
            "{$employee->employee_number},2027-02-30,2027-02-30 09:00,",
            "{$employee->employee_number},2027-01-12,,2027-01-12 17:00",
        ]);

        Storage::disk('local')->assertDirectoryEmpty('attendance-imports');
        $this->assertDatabaseCount('attendance_punches', 0);
        $previewUrl = route('hr.attendance.batch', $id);
        $this->get($previewUrl)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('hr/attendance/batch')->where('batch.timezone', 'Asia/Manila')
            ->where('summary', ['valid' => 2, 'duplicate' => 1, 'rejected' => 4])
            ->where('rows.0.line', 2)->where('rows.0.clock_out_at', '2027-01-11 17:00:00')
            ->where('rows.1.status', 'duplicate')->where('rows.2.clock_out_at', null)
            ->where('rows.3.reason', 'Employee number is required and must identify an employee in this company.')
            ->where('rows.4.reason', 'Employee number is required and must identify an employee in this company.')
            ->where('rows.5.status', 'rejected')->where('rows.6.reason', 'Clock-in is required.'));

        $confirmUrl = route('hr.attendance.confirm', $id);
        $this->from($previewUrl)->post($confirmUrl)->assertSessionHasErrors('acknowledge_excluded');
        $this->from($previewUrl)->post($confirmUrl, [
            'file' => AttendanceFixtures::csv(['UNKNOWN,2027-01-12,2027-01-12 09:00,']),
            'acknowledge_excluded' => 'on',
        ])->assertSessionHasErrors('file');
        $this->assertDatabaseCount('attendance_punches', 0);

        $this->post($confirmUrl, ['acknowledge_excluded' => 'on', 'rows' => []])
            ->assertRedirect($previewUrl)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendance_punches', 2);
        $this->assertDatabaseHas('attendance_imports', [
            'id' => $id, 'actor_id' => $officer->id, 'source_name' => 'attendance.csv',
        ]);
        $this->assertSame(
            DB::table('attendance_imports')->where('id', $id)->value('fingerprint'),
            DB::table('attendance_imports')->where('id', $id)->value('confirmed_fingerprint'),
        );
        $this->assertDatabaseHas('attendance_punches', [
            'attendance_import_id' => $id, 'employee_id' => $employee->id, 'source_line' => 2,
            'clock_in_at' => '2027-01-11 15:30:00', 'clock_out_at' => '2027-01-11 17:00:00',
        ]);
        $this->assertDatabaseHas('attendance_punches', [
            'attendance_import_id' => $id, 'source_line' => 4, 'clock_out_at' => null, 'exception' => 'missing_clock_out',
        ]);
        $this->get($previewUrl)->assertInertia(fn (AssertableInertia $page) => $page->where('rows.0.source.clock_in', '2027-01-11T23:30:00+08:00')
            ->where('batch.confirmed_at', fn ($value): bool => is_string($value)));
        $this->post($confirmUrl, ['acknowledge_excluded' => 'on'])->assertSessionHasErrors('batch');
        $this->assertDatabaseCount('attendance_punches', 2);
    }

    public function test_equivalent_punches_and_file_replays_are_excluded_even_after_rename(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $employee = Employee::factory()->create();
        $line = "{$employee->employee_number},2027-01-11,2027-01-11 09:00,2027-01-11 17:00";
        $first = $this->preview([$line]);
        $sameBytes = $this->preview([$line], 'concurrent-preview.csv');
        $this->post(route('hr.attendance.confirm', $first))->assertSessionHasNoErrors();
        $this->post(route('hr.attendance.confirm', $sameBytes))->assertSessionHasErrors('batch');
        $this->post(route('hr.attendance.preview'), [
            'file' => AttendanceFixtures::csv([$line], 'renamed.csv'), 'timezone' => 'Asia/Manila',
        ])->assertSessionHasErrors(['file' => 'This file has already been imported.']);

        $equivalent = $this->preview(["{$employee->employee_number},2027-01-11,2027-01-11T01:00:00Z,2027-01-11T09:00:00Z"], 'other-device.csv');
        $this->get(route('hr.attendance.batch', $equivalent))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rows.0.reason', 'Punch already imported.')->where('summary.duplicate', 1));
        $this->post(route('hr.attendance.confirm', $equivalent), ['acknowledge_excluded' => 'on'])->assertSessionHasErrors('batch');
        $this->assertDatabaseCount('attendance_punches', 1);
    }

    public function test_a_late_conflict_between_reviewed_batches_rolls_back_all_punches_and_the_file_claim(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->withRole('hr_officer')->create());
        $employee = Employee::factory()->create();
        $shared = "{$employee->employee_number},2027-01-11,2027-01-11 09:00,";
        $rows = [];
        for ($minute = 0; $minute < 75; $minute++) {
            $clockIn = sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
            $rows[] = "{$employee->employee_number},2027-01-11,2027-01-11 {$clockIn},";
        }

        $winner = $this->preview([$shared]);
        $stale = $this->preview([...$rows, $shared], 'stale.csv');
        $this->post(route('hr.attendance.confirm', $winner))->assertSessionHasNoErrors();
        $this->post(route('hr.attendance.confirm', $stale))->assertSessionHasErrors('batch');

        $this->assertDatabaseCount('attendance_punches', 1);
        $this->assertDatabaseHas('attendance_imports', ['id' => $stale, 'confirmed_at' => null, 'confirmed_fingerprint' => null]);
        $this->get(route('hr.attendance.batch', $stale))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('summary.valid', 76)->where('rows.75.status', 'valid'));
        $reviewAgain = $this->preview([...$rows, $shared], 'stale.csv');
        $this->post(route('hr.attendance.confirm', $reviewAgain), ['acknowledge_excluded' => 'on'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('attendance_punches', 76);
    }

    public function test_viewers_browse_source_punches_but_only_managers_can_append_a_correction(): void
    {
        $officer = User::factory()->withRole('hr_officer')->create();
        $viewer = User::factory()->withRole('payroll_officer')->create();
        $punch = AttendanceFixtures::punch($officer);
        $source = DB::table('attendance_punches')->where('id', $punch)->value('source_values');
        $recordUrl = route('hr.attendance.show', $punch);
        $correctUrl = route('hr.attendance.correct', $punch);
        $correction = ['clock_in' => '2027-01-11 09:00', 'clock_out' => '2027-01-11 17:00', 'reason' => 'Verified source log'];
        $this->actingAs($viewer)->get(route('hr.attendance.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('punches.data.0.exception', 'missing_clock_out')->where('punches.data.0.correction_count', 0));
        $this->get($recordUrl)->assertOk();
        $this->get(route('hr.attendance.create'))->assertForbidden();
        $this->post($correctUrl, $correction)->assertForbidden();

        $this->actingAs($officer)->from($recordUrl)->post($correctUrl, [...$correction, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->post($correctUrl, $correction)->assertSessionHasNoErrors();
        $this->assertSame($source, DB::table('attendance_punches')->where('id', $punch)->value('source_values'));
        $this->assertDatabaseHas('attendance_punches', ['id' => $punch, 'clock_out_at' => null]);
        $this->get($recordUrl)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('punch.clock_out_at', null)->where('corrections.0.reason', 'Verified source log')
            ->where('corrections.0.actor_id', $officer->id)->where('corrections.0.clock_out_at', '2027-01-11 09:00:00'));
    }

    public function test_batch_lookup_is_private_to_the_actor_and_records_are_scoped_before_rendering(): void
    {
        $officer = User::factory()->withRole('hr_officer')->create();
        $otherOfficer = User::factory()->withRole('hr_officer')->create();
        $punch = AttendanceFixtures::punch($otherOfficer);
        $batch = (int) DB::table('attendance_punches')->where('id', $punch)->value('attendance_import_id');
        $this->actingAs($officer)->get(route('hr.attendance.batch', $batch))->assertNotFound();
        $this->post(route('hr.attendance.confirm', $batch))->assertNotFound();

        $foreign = Company::create(['name' => 'Other company']);
        $foreignBatch = AttendanceFixtures::batch($officer, $foreign);
        $foreignPunch = AttendanceFixtures::punch($officer, $foreign);
        $this->get(route('hr.attendance.batch', $foreignBatch))->assertNotFound();
        $this->post(route('hr.attendance.confirm', $foreignBatch))->assertNotFound();
        $this->get(route('hr.attendance.show', $foreignPunch))->assertNotFound();
        $this->post(route('hr.attendance.correct', $foreignPunch))->assertNotFound();
        $this->get(route('hr.attendance.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('punches.data', 1)->where('punches.data.0.id', $punch));
    }

    public function test_invalid_upload_cleans_up_private_storage_and_persists_no_preview(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->withRole('hr_officer')->create())->post(route('hr.attendance.preview'), [
            'file' => UploadedFile::fake()->createWithContent('bad.csv', "employee_no,work_date,clock_in,clock_out\n\xff"),
            'timezone' => 'Asia/Manila',
        ])->assertSessionHasErrors(['file' => 'Upload a UTF-8 CSV file.']);
        Storage::disk('local')->assertDirectoryEmpty('attendance-imports');
        $this->assertDatabaseCount('attendance_imports', 0);
    }

    /** @param list<string> $rows */
    private function preview(array $rows, string $name = 'attendance.csv'): int
    {
        $this->post(route('hr.attendance.preview'), [
            'file' => AttendanceFixtures::csv($rows, $name), 'timezone' => 'Asia/Manila',
        ])->assertSessionHasNoErrors();
        $id = (int) DB::table('attendance_imports')->max('id');
        $this->assertGreaterThan(0, $id);

        return $id;
    }
}
