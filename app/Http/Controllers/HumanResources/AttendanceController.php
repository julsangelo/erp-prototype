<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Support\AttendanceCsv;
use App\Support\AttendanceImports;
use App\Support\ShiftPattern;
use App\Support\Timekeeping;
use App\Support\TimekeepingSources;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class AttendanceController extends Controller
{
    public function __construct(private readonly AttendanceImports $imports) {}

    public function index(): Response
    {
        $punches = $this->imports->punches(Company::current())
            ->join('employees', function ($join): void {
                $join->on('employees.id', 'attendance_punches.employee_id')->on('employees.company_id', 'attendance_punches.company_id');
            })
            ->select(
                'attendance_punches.id', 'employees.employee_number', 'attendance_punches.work_date',
                'attendance_punches.clock_in_at', 'attendance_punches.clock_out_at', 'attendance_punches.exception',
            )
            ->selectSub(DB::table('attendance_corrections')->selectRaw('count(*)')
                ->whereColumn('attendance_punch_id', 'attendance_punches.id'), 'correction_count')
            ->orderByDesc('attendance_punches.work_date')->orderByDesc('attendance_punches.id')->paginate(30);

        return Inertia::render('hr/attendance/index', ['punches' => $punches]);
    }

    public function create(): Response
    {
        return Inertia::render('hr/attendance/upload', ['defaultTimezone' => ShiftPattern::DefaultTimezone]);
    }

    public function preview(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'extensions:csv', 'max:'.AttendanceCsv::MaxKilobytes],
            'timezone' => ['required', 'string', 'max:64', 'timezone'],
        ]);
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        $id = $this->imports->preview(Company::current(), (int) $request->user()?->getAuthIdentifier(), $file, (string) $request->string('timezone'));

        return to_route('hr.attendance.batch', $id);
    }

    public function batch(Request $request, int $attendanceImport): Response
    {
        $batch = $this->imports->batches(Company::current())->where('actor_id', $request->user()?->getAuthIdentifier())
            ->where('id', $attendanceImport)->first();
        abort_if($batch === null, 404);

        $rows = $this->imports->reviewedRows($batch);
        $summary = ['valid' => 0, 'duplicate' => 0, 'rejected' => 0];
        $preview = [];
        foreach ($rows as $row) {
            $summary[$row['status']]++;
            $preview[] = [
                'line' => $row['line'],
                'status' => $row['status'],
                'reason' => $row['reason'],
                'source' => $row['source'],
                'clock_in_at' => $row['punch']['clock_in_at'] ?? null,
                'clock_out_at' => $row['punch']['clock_out_at'] ?? null,
            ];
        }

        return Inertia::render('hr/attendance/batch', [
            'batch' => [
                'id' => (int) $batch->id,
                'source_name' => $batch->source_name,
                'timezone' => $batch->timezone,
                'confirmed_at' => $batch->confirmed_at,
            ],
            'summary' => $summary,
            'rows' => $preview,
        ]);
    }

    public function confirm(Request $request, int $attendanceImport): RedirectResponse
    {
        $request->validate(['file' => ['prohibited'], 'acknowledge_excluded' => ['sometimes', 'accepted']]);

        $this->imports->confirm(Company::current(), (int) $request->user()?->getAuthIdentifier(), $attendanceImport, $request->boolean('acknowledge_excluded'));

        return to_route('hr.attendance.batch', $attendanceImport);
    }

    public function show(int $attendancePunch): Response
    {
        $company = Company::current();
        $punch = $this->imports->punches($company)->where('id', $attendancePunch)->first();
        abort_if($punch === null, 404);

        $batch = $this->imports->batches($company)->where('id', $punch->attendance_import_id)
            ->first(['source_name', 'timezone', 'fingerprint', 'actor_id', 'confirmed_at']);
        abort_if($batch === null, 404);

        return Inertia::render('hr/attendance/show', [
            'punch' => [
                'id' => (int) $punch->id,
                'source_line' => (int) $punch->source_line,
                'source' => json_decode($punch->source_values, true, flags: JSON_THROW_ON_ERROR),
                'work_date' => $punch->work_date,
                'clock_in_at' => $punch->clock_in_at,
                'clock_out_at' => $punch->clock_out_at,
                'exception' => $punch->exception,
            ],
            'batch' => $batch,
            'corrections' => DB::table('attendance_corrections')->where('attendance_punch_id', $attendancePunch)
                ->orderByDesc('id')->get(['id', 'actor_id', 'clock_in_at', 'clock_out_at', 'reason', 'created_at', 'decision', 'decision_reason', 'adjustment_period_id']),
        ]);
    }

    public function correct(Request $request, int $attendancePunch, AttendanceCsv $csv, Timekeeping $timekeeping, TimekeepingSources $sources): RedirectResponse
    {
        $company = Company::current();
        $punch = $this->imports->punches($company)->where('id', $attendancePunch)->first();
        abort_if($punch === null, 404);
        $batch = $this->imports->batches($company)->where('id', $punch->attendance_import_id)->first(['timezone']);
        abort_if($batch === null, 404);

        $request->validate([
            'clock_in' => ['required', 'string', 'max:32'],
            'clock_out' => ['required', 'string', 'max:32'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $times = $csv->punches($punch->work_date, (string) $request->string('clock_in'), (string) $request->string('clock_out'), new DateTimeZone($batch->timezone));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['punches' => $exception->getMessage()]);
        }

        $adjustmentPeriod = DB::transaction(function () use ($company, $punch, $attendancePunch, $request, $times, $timekeeping, $sources): ?int {
            $employee = Employee::query()->forCompany($company)->whereKey((int) $punch->employee_id)->lockForUpdate()->firstOrFail();
            $previous = DB::table('attendance_corrections')->where('attendance_punch_id', $attendancePunch)
                ->whereNull('adjustment_period_id')->where('decision', 'approved')->orderByDesc('id')->first();
            $oldDate = $sources->workDate($employee, $punch->work_date, $previous->clock_in_at ?? $punch->clock_in_at, $previous->clock_out_at ?? $punch->clock_out_at);
            $newDate = $sources->workDate($employee, $punch->work_date, $times['clock_in_at'], $times['clock_out_at']);
            $originalCutoff = DB::table('timekeeping_locked_punches')->where('attendance_punch_id', $attendancePunch)->value('payroll_period_id');
            $adjustmentPeriod = $originalCutoff === null
                ? ($timekeeping->lockedPeriod($employee, $oldDate) ?? $timekeeping->lockedPeriod($employee, $newDate))
                : (int) $originalCutoff;
            DB::table('attendance_corrections')->insert([
                'attendance_punch_id' => $attendancePunch,
                'actor_id' => $request->user()?->getAuthIdentifier(),
                'clock_in_at' => $times['clock_in_at'],
                'clock_out_at' => $times['clock_out_at'],
                'reason' => (string) $request->string('reason'),
                'created_at' => now(),
                'adjustment_period_id' => $adjustmentPeriod,
            ]);

            return $adjustmentPeriod;
        }, attempts: 3);

        Inertia::flash('message', $adjustmentPeriod === null
            ? 'Attendance correction submitted for review.'
            : 'Attendance correction recorded as a supplemental adjustment.');

        return back();
    }
}
