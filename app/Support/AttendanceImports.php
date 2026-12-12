<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Employee;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * @phpstan-import-type CsvRow from AttendanceCsv
 *
 * @phpstan-type CanonicalPunch array{work_date: string, clock_in_at: string, clock_out_at: string|null, employee_id: int, fingerprint: string, exception: string|null}
 * @phpstan-type ReviewedRow array{line: int, source: CsvRow['source'], reason: string|null, status: 'valid'|'duplicate'|'rejected', punch: CanonicalPunch|null}
 */
final readonly class AttendanceImports
{
    public function __construct(private AttendanceCsv $csv, private Timekeeping $timekeeping) {}

    public function preview(Company $company, int $actor, UploadedFile $file, string $timezone): int
    {
        $disk = Storage::disk('local');
        $directory = 'attendance-imports';
        $filename = Str::uuid().'.csv';
        $path = $directory.'/'.$filename;

        try {
            if ($disk->putFileAs($directory, $file, $filename, 'private') === false) {
                throw ValidationException::withMessages(['file' => 'The upload could not be saved. Try again.']);
            }

            $contents = $disk->get($path);
            if ($contents === null) {
                throw ValidationException::withMessages(['file' => 'The upload could not be read. Try again.']);
            }

            $fingerprint = hash('sha256', $contents);
            if ($this->batches($company)->where('confirmed_fingerprint', $fingerprint)->exists()) {
                throw ValidationException::withMessages(['file' => 'This file has already been imported.']);
            }

            try {
                $rows = $this->csv->rows($contents);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['file' => $exception->getMessage()]);
            }
            $reviewed = $this->review($company, $rows, new DateTimeZone($timezone));
        } finally {
            if (! $disk->delete($path)) {
                logger()->warning('An attendance upload could not be removed from private storage.', ['path' => $path]);
            }
        }

        return (int) $this->batches($company)->insertGetId([
            'company_id' => $company->id,
            'actor_id' => $actor,
            'source_name' => mb_substr(mb_scrub($file->getClientOriginalName(), 'UTF-8'), 0, 255),
            'timezone' => $timezone,
            'fingerprint' => $fingerprint,
            'reviewed_rows' => json_encode($reviewed, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function confirm(Company $company, int $actor, int $batchId, bool $acknowledged): void
    {
        try {
            DB::transaction(function () use ($company, $actor, $batchId, $acknowledged): void {
                $query = $this->batches($company)->where('actor_id', $actor)->where('id', $batchId);
                $batch = (clone $query)->lockForUpdate()->first();
                abort_if($batch === null, 404);

                if ($batch->confirmed_at !== null) {
                    throw ValidationException::withMessages(['batch' => 'This batch has already been confirmed.']);
                }

                $rows = $this->reviewedRows($batch);
                $valid = array_filter($rows, fn (array $row): bool => $row['status'] === 'valid');
                if ($valid === []) {
                    throw ValidationException::withMessages(['batch' => 'This batch has no valid rows to confirm.']);
                }
                if (count($valid) !== count($rows) && ! $acknowledged) {
                    throw ValidationException::withMessages(['acknowledge_excluded' => 'Acknowledge the excluded rows before confirming.']);
                }

                $records = [];
                $employeeIds = [];
                foreach ($valid as $row) {
                    $punch = $row['punch'] ?? throw new LogicException('A valid attendance row must contain a canonical punch.');
                    $employeeIds[$punch['employee_id']] = $punch['employee_id'];
                    $records[] = [
                        ...$punch,
                        'company_id' => $company->id,
                        'attendance_import_id' => $batchId,
                        'source_line' => $row['line'],
                        'source_values' => json_encode($row['source'], JSON_THROW_ON_ERROR),
                    ];
                }

                $employees = Employee::query()->forCompany($company)->whereIntegerInRaw('id', $employeeIds)
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                foreach ($records as $record) {
                    $employee = $employees->get($record['employee_id']);
                    if ($employee === null) {
                        throw ValidationException::withMessages(['batch' => 'An employee changed after validation. Upload the file again to review it.']);
                    }
                    $this->timekeeping->checkImportedPunch($employee, $record['work_date'], $record['clock_in_at'], $record['clock_out_at']);
                }

                $query->update(['confirmed_fingerprint' => $batch->fingerprint, 'confirmed_at' => now()]);
                // Stay within SQLite's parameter limit and roll back every chunk on conflict.
                foreach (array_chunk($records, 75) as $chunk) {
                    $this->punches($company)->insert($chunk);
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['batch' => 'This file or one of its punches was imported after validation. Upload the file again to review the conflicts.']);
        }
    }

    public function batches(Company $company): Builder
    {
        return DB::table('attendance_imports')->where('company_id', $company->id);
    }

    public function punches(Company $company): Builder
    {
        return DB::table('attendance_punches')->where('attendance_punches.company_id', $company->id);
    }

    /** @return list<ReviewedRow> */
    public function reviewedRows(stdClass $batch): array
    {
        return json_decode($batch->reviewed_rows, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  list<CsvRow>  $rows
     * @return list<ReviewedRow>
     */
    private function review(Company $company, array $rows, DateTimeZone $timezone): array
    {
        $numbers = array_unique(array_map(fn (array $row): string => trim($row['source']['employee_no'] ?? ''), $rows));
        $employees = Employee::query()->forCompany($company)->whereIn('employee_number', $numbers)->pluck('id', 'employee_number');

        $reviewed = [];
        foreach ($rows as $row) {
            $source = $row['source'];
            try {
                if ($source === null) {
                    throw new InvalidArgumentException($row['reason'] ?? 'Malformed CSV row.');
                }

                $number = trim($source['employee_no']);
                $employeeId = $number === '' ? null : $employees->get($number);
                if ($employeeId === null) {
                    throw new InvalidArgumentException('Employee number is required and must identify an employee in this company.');
                }

                $times = $this->csv->punches($source['work_date'], $source['clock_in'], $source['clock_out'], $timezone);
                $fingerprint = hash('sha256', implode('|', [$employeeId, $times['clock_in_at'], $times['clock_out_at'] ?? '']));
                $exception = $times['clock_out_at'] === null ? 'missing_clock_out' : null;
                $reviewed[] = [
                    ...$row,
                    'status' => 'valid',
                    'reason' => $exception === null ? null : 'Missing clock-out. An unresolved exception will be opened.',
                    'punch' => [...$times, 'employee_id' => (int) $employeeId, 'fingerprint' => $fingerprint, 'exception' => $exception],
                ];
            } catch (InvalidArgumentException $exception) {
                $reviewed[] = [...$row, 'status' => 'rejected', 'reason' => $exception->getMessage(), 'punch' => null];
            }
        }

        $fingerprints = array_column(array_filter(array_column($reviewed, 'punch')), 'fingerprint');
        $existing = array_fill_keys($this->punches($company)->whereIn('fingerprint', $fingerprints)->pluck('fingerprint')->all(), true);
        $seen = [];
        foreach ($reviewed as &$row) {
            $punch = $row['punch'];
            if ($punch === null) {
                continue;
            }

            $fingerprint = $punch['fingerprint'];
            if (isset($existing[$fingerprint]) || isset($seen[$fingerprint])) {
                $row['status'] = 'duplicate';
                $row['reason'] = isset($existing[$fingerprint]) ? 'Punch already imported.' : 'Duplicate punch in this file.';
                $row['punch'] = null;
            }
            $seen[$fingerprint] = true;
        }
        unset($row);

        return $reviewed;
    }
}
