<?php

namespace Tests\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Support\AttendanceImports;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class AttendanceFixtures
{
    /** @param list<string> $rows */
    public static function csv(array $rows, string $name = 'attendance.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "employee_no,work_date,clock_in,clock_out\n".implode("\n", $rows)."\n");
    }

    public static function batch(User $actor, ?Company $company = null): int
    {
        Storage::fake('local');
        $company ??= Company::current();
        $employee = Employee::factory()->create(['company_id' => $company->id]);
        $file = self::csv(["{$employee->employee_number},2027-01-11,2027-01-11 09:00,"]);

        return app(AttendanceImports::class)->preview($company, $actor->id, $file, 'Asia/Manila');
    }

    public static function punch(User $actor, ?Company $company = null): int
    {
        $company ??= Company::current();
        $batch = self::batch($actor, $company);
        $imports = app(AttendanceImports::class);
        if ($company->id !== Company::current()->id) {
            $preview = $imports->batches($company)->where('id', $batch)->firstOrFail();
            $row = $imports->reviewedRows($preview)[0];

            return (int) DB::table('attendance_punches')->insertGetId([
                ...($row['punch'] ?? throw new \LogicException('Expected a canonical punch.')),
                'company_id' => $company->id,
                'attendance_import_id' => $batch,
                'source_line' => $row['line'],
                'source_values' => json_encode($row['source'], JSON_THROW_ON_ERROR),
            ]);
        }
        $imports->confirm($company, $actor->id, $batch, false);

        return (int) DB::table('attendance_punches')->where('attendance_import_id', $batch)->value('id');
    }
}
