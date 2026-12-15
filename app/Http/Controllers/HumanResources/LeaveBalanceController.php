<?php

namespace App\Http\Controllers\HumanResources;

use App\Http\Controllers\Controller;
use App\Http\Requests\HumanResources\RecordLeaveBalanceRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use App\Support\LeaveBalance;
use App\Support\ShiftPattern;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class LeaveBalanceController extends Controller
{
    public function index(Request $request, LeaveBalance $balance): Response
    {
        return $this->render($request, $balance, null);
    }

    public function show(Request $request, LeaveBalance $balance, Employee $employeeRecord): Response
    {
        abort_unless($employeeRecord->company_id === Company::current()->id, 404);

        return $this->render($request, $balance, $employeeRecord);
    }

    public function store(RecordLeaveBalanceRequest $request, LeaveBalance $balance, Employee $employeeRecord): RedirectResponse
    {
        $type = LeaveType::query()->where('company_id', Company::current()->id)->findOrFail($request->integer('leave_type'));
        $balance->recordManual(
            $employeeRecord, $type, $request->string('kind')->toString(), $request->units(),
            $request->string('effective_on')->toString(), $request->string('reason')->toString(),
            $request->string('transaction')->toString(), $request->user()->id,
        );

        Inertia::flash('message', 'Leave balance entry recorded.');

        return to_route('hr.employees.leave-balances.show', $employeeRecord);
    }

    private function render(Request $request, LeaveBalance $balance, ?Employee $employee): Response
    {
        $company = Company::current();
        $search = $request->string('search')->trim()->limit(100, '')->toString();
        $types = $employee === null ? null : LeaveType::query()->where('company_id', $company->id)
            ->orderBy('code')->get(['id', 'code', 'name', 'treatment', 'is_active']);
        $totals = $employee === null ? null : $balance->totals($employee)->keyBy('leave_type_id');
        $canRecord = $employee !== null && Gate::allows('hr.leave.manage');

        return Inertia::render('hr/leave-balances', [
            'search' => $search,
            'employees' => Employee::query()->where('company_id', $company->id)
                ->when($search !== '', fn ($query) => $query->whereAny(['employee_number', 'legal_name', 'display_name'], 'like', "%{$search}%"))
                ->orderBy('legal_name')->orderBy('id')
                ->paginate(15, ['id', 'employee_number', 'legal_name', 'display_name'], 'employee_page')->withQueryString(),
            'selectedEmployee' => $employee?->only(['id', 'employee_number', 'legal_name', 'display_name']),
            'banks' => $types?->filter(fn (LeaveType $type): bool => $type->is_active || isset($totals[$type->id]))
                ->map(function (LeaveType $type) use ($totals): array {
                    $row = $totals[$type->id] ?? null;
                    $credits = $row->credit_units ?? 0;
                    $used = $row->consumed_units ?? 0;
                    $reserved = $row->reserved_units ?? 0;

                    return [
                        ...$type->only(['id', 'name', 'code', 'treatment', 'is_active']),
                        'credit_units' => $credits, 'consumed_units' => $used, 'reserved_units' => $reserved,
                        'available_units' => $credits - $used - $reserved,
                    ];
                })->values() ?? [],
            'ledger' => $employee === null ? null : $balance->entries($employee)
                ->orderByDesc('effective_on')->orderByDesc('id')->paginate(20, [
                    'id', 'leave_type_id', 'kind', 'effective_on', 'expires_on', 'quantity_units', 'reason',
                ], 'ledger_page')->withQueryString()->through(fn (LeaveBalanceEntry $entry): array => [
                    ...$entry->only(['id', 'leave_type_id', 'kind', 'quantity_units', 'reason']),
                    'effective_on' => $entry->effective_on->toDateString(),
                    'expires_on' => $entry->expires_on?->toDateString(),
                ]),
            'transaction' => $canRecord ? Str::uuid()->toString() : null,
            'today' => now(ShiftPattern::DefaultTimezone)->toDateString(),
        ]);
    }
}
