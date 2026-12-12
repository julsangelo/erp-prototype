<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Support\Timekeeping;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

class TimekeepingController extends Controller
{
    public function __construct(private readonly Timekeeping $timekeeping) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canAny(['hr.timekeeping.view', 'hr.employees.team.view']), 403);
        $exceptions = $request->boolean('exceptions');
        $days = $this->timekeeping->scopedDays(Company::current(), $user)
            ->whereNull('payroll_periods.locked_at')
            ->when($exceptions, fn ($query) => $query->whereJsonLength('timekeeping_days.input->exceptions', '>', 0))
            ->orderByDesc('timekeeping_days.work_date')->orderByDesc('timekeeping_days.id')
            ->paginate(30, ['timekeeping_days.*', 'employees.employee_number'])
            ->through(fn (stdClass $row): array => [
                ...$this->timekeeping->serializeDay($row),
                'assigned' => (int) $row->assigned_user_id === $user->id,
            ]);

        return Inertia::render('hr/timekeeping/index', ['days' => $days, 'exceptions' => $exceptions]);
    }

    public function decide(Request $request, int $timekeepingDay): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && ($user->can('hr.timekeeping.view') || $user->can('hr.employees.team.view')), 403);
        $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'in:approve_time,approved,rejected'],
            'punch' => ['nullable', 'integer', 'min:1', 'prohibited_if:decision,approve_time'],
            'reason' => ['required_unless:decision,approve_time', 'nullable', 'string', 'max:1000'],
        ]);
        $this->timekeeping->decide(
            $user, $timekeepingDay, $request->integer('revision'), (string) $request->string('decision'),
            $request->filled('punch') ? $request->integer('punch') : null,
            $request->filled('reason') ? (string) $request->string('reason') : null,
        );

        return back();
    }

    public function cutoff(PayrollGroup $payrollGroup, PayrollPeriod $period): Response
    {
        $checklist = $this->timekeeping->checklist($payrollGroup, $period);

        return Inertia::render('hr/timekeeping/cutoff', [
            'group' => $payrollGroup->only(['id', 'name']),
            'period' => $period->only(['id', 'cutoff_start', 'cutoff_end', 'locked_at', 'night_starts_at', 'night_ends_at']),
            'checklist' => $checklist,
        ]);
    }

    public function prepare(Request $request, PayrollGroup $payrollGroup, PayrollPeriod $period): RedirectResponse
    {
        $request->validate([
            'night_starts_at' => ['nullable', 'required_with:night_ends_at', 'date_format:H:i'],
            'night_ends_at' => ['nullable', 'required_with:night_starts_at', 'date_format:H:i', 'different:night_starts_at'],
        ]);
        $this->timekeeping->prepare(
            $payrollGroup, $period,
            $request->filled('night_starts_at') ? (string) $request->string('night_starts_at') : null,
            $request->filled('night_ends_at') ? (string) $request->string('night_ends_at') : null,
        );

        return to_route('hr.payroll-groups.periods.cutoff', [$payrollGroup, $period]);
    }
}
