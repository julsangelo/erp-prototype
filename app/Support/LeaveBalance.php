<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveType;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * @phpstan-type Entries Collection<int, LeaveBalanceEntry>
 * @phpstan-type Lot array{remaining: int, entry: LeaveBalanceEntry}
 */
final readonly class LeaveBalance
{
    public function __construct(private EmploymentHistory $employmentHistory) {}

    /** @return Builder<LeaveBalanceEntry> */
    public function entries(Employee $employee): Builder
    {
        abort_unless($employee->company_id === Company::current()->id, 404);

        return LeaveBalanceEntry::query()->where('company_id', $employee->company_id)->where('employee_id', $employee->id);
    }

    /** @return Collection<int, LeaveBalanceEntry> */
    public function totals(Employee $employee): Collection
    {
        return $this->entries($employee)->select('leave_type_id')
            ->selectRaw('SUM(credit_units) AS credit_units, SUM(consumed_units) AS consumed_units, SUM(reserved_units) AS reserved_units')
            ->groupBy('leave_type_id')->get();
    }

    public function recordManual(Employee $employee, LeaveType $type, string $kind, int $units, string $on, string $reason, string $submission, int $actorId): LeaveBalanceEntry
    {
        $key = $kind === 'opening' ? 'opening' : $this->key('adjustment', $submission);

        return $this->transact($employee, $type, function (Employee $employee, LeaveType $type, Collection $entries) use ($kind, $units, $on, $reason, $key, $actorId): LeaveBalanceEntry {
            $existing = $entries->firstWhere('transaction_key', $key);
            if ($existing !== null) {
                $this->require($existing->quantity_units === $units && $existing->effective_on->toDateString() === $on
                    && $existing->reason === $reason && $existing->created_by === $actorId,
                    'transaction', 'This opening balance or submission already exists.');

                return $existing;
            }

            $this->require($type->is_active && $type->isPaid(), 'leave_type', 'Choose an active paid leave type.');
            $this->require(in_array($kind, ['opening', 'adjustment'], true) && $units !== 0 && abs($units) <= 20_000 && trim($reason) !== '',
                'days', 'Enter a non-zero whole or half-day quantity and a reason.');
            $this->require($kind !== 'opening' || ($units > 0 && $entries->isEmpty()), 'kind', 'An opening balance must be the first entry in a bank and must be positive.');
            if ($kind === 'adjustment') {
                $this->settle($employee, $type, $entries, $on);
            }

            $allocations = $units < 0 ? $this->allocate($entries, -$units) : [];

            $entry = $this->append($employee, $type, $entries, $key, $kind, $on, $units, $reason, credit: $units, allocations: $allocations, actorId: $actorId);
            ActivityLogger::record("hr.leave.balance.{$kind}", $entry, 'Leave balance entry recorded.');

            return $entry;
        });
    }

    /**
     * Reserve on submission. Use the request's stable identifier as $requestKey
     * and the posting date as $on. Eligibility can be checked on the first leave date.
     */
    public function reserve(Employee $employee, LeaveType $type, string $requestKey, int $units, string $on, ?int $actorId = null, ?string $leaveOn = null): LeaveBalanceEntry
    {
        $key = $this->key('reserve', $requestKey);

        return $this->transact($employee, $type, function (Employee $employee, LeaveType $type, Collection $entries) use ($key, $units, $on, $actorId, $leaveOn): LeaveBalanceEntry {
            $existing = $entries->firstWhere('transaction_key', $key);
            if ($existing !== null) {
                $this->require($existing->quantity_units === $units, 'transaction', 'This request already has a different reserved quantity.');

                return $existing;
            }

            $this->require($type->is_active, 'leave_type', 'Choose an active leave type.');
            $this->require($units > 0 && $units <= 20_000, 'days', 'Enter a positive whole or half-day quantity.');
            $this->require($this->eligible($employee, $type, $leaveOn ?? $on), 'leave_type', 'The employee is ineligible for this leave type.');
            $this->settle($employee, $type, $entries, $on);
            $allocations = $type->isPaid() ? $this->allocate($entries, $units) : [];

            return $this->append($employee, $type, $entries, $key, 'reservation', $on, $units, 'Leave submitted.',
                reserved: $type->isPaid() ? $units : 0, allocations: $allocations, actorId: $actorId);
        });
    }

    public function approve(Employee $employee, LeaveType $type, string $requestKey, string $on, ?int $actorId = null): LeaveBalanceEntry
    {
        return $this->finish($employee, $type, $requestKey, $on, 'approval', $actorId);
    }

    public function cancel(Employee $employee, LeaveType $type, string $requestKey, string $on, ?int $actorId = null): LeaveBalanceEntry
    {
        return $this->finish($employee, $type, $requestKey, $on, 'cancellation', $actorId);
    }

    /** Bring a single bank through all configured boundaries up to this date. Replays are safe. */
    public function process(Employee $employee, LeaveType $type, string $through): void
    {
        $this->transact($employee, $type, function (Employee $employee, LeaveType $type, Collection $entries) use ($through): void {
            if (($entries->last()?->effective_on->toDateString() ?? '') <= $through) {
                $this->settle($employee, $type, $entries, $through);
            }
        });
    }

    private function finish(Employee $employee, LeaveType $type, string $requestKey, string $on, string $kind, ?int $actorId): LeaveBalanceEntry
    {
        $key = $this->key($kind, $requestKey);

        return $this->transact($employee, $type, function (Employee $employee, LeaveType $type, Collection $entries) use ($requestKey, $on, $kind, $key, $actorId): LeaveBalanceEntry {
            if (($existing = $entries->firstWhere('transaction_key', $key)) !== null) {
                return $existing;
            }

            $reservation = $entries->firstWhere('transaction_key', $this->key('reserve', $requestKey));
            if ($reservation === null) {
                throw ValidationException::withMessages(['transaction' => 'Submit this leave before approving or cancelling it.']);
            }
            $approval = $entries->firstWhere('transaction_key', $this->key('approval', $requestKey));
            $this->require($kind === 'cancellation' || $entries->firstWhere('transaction_key', $this->key('cancellation', $requestKey)) === null,
                'transaction', 'A cancelled reservation cannot be approved.');

            $this->settle($employee, $type, $entries, $on);
            $held = $reservation->reserved_units;
            $released = $kind === 'cancellation' ? array_map(fn (int $units): int => -$units, $reservation->allocations) : [];
            $entry = $this->append($employee, $type, $entries, $key, $kind, $on, $reservation->quantity_units,
                $kind === 'approval' ? 'Leave approved.' : 'Leave cancelled.',
                consumed: $kind === 'approval' ? $held : -($approval->consumed_units ?? 0),
                reserved: $approval === null ? -$held : 0,
                allocations: $released, actorId: $actorId);

            if ($released !== []) {
                $this->expire($employee, $type, $entries, $on, $this->key('release-expiry', $requestKey));
            }

            return $entry;
        });
    }

    /** @param Entries $entries */
    private function settle(Employee $employee, LeaveType $type, Collection $entries, string $through): void
    {
        $end = ShiftPattern::workDate($through);
        $lastDay = $entries->last()?->effective_on->toDateString();
        $this->require($lastDay === null || $lastDay <= $through, 'effective_on', 'Use a date on or after the latest ledger entry.');

        if ($type->is_active && $type->isPaid()) {
            $start = $type->policy_starts_on?->toDateString();
            $hasAccrual = $type->accrual_frequency !== 'none';
            $hasCarryover = $type->carryover_month !== null;
            $this->require(! ($hasAccrual || $hasCarryover) || $start !== null, 'policy', 'Set the leave policy start date.');
            $this->require(! $hasAccrual || ($type->accrual_units ?? 0) > 0, 'policy', 'Configure a positive accrual quantity.');
            $this->require(! $hasCarryover || ($type->carryover_limit_units !== null && $type->carryover_expiry_days !== null),
                'policy', 'Configure a carryover limit and when carried leave expires.');

            if ($start !== null && ($hasAccrual || $hasCarryover)) {
                $from = ShiftPattern::workDate(max($start, $lastDay ?? $start));
                foreach (LeavePolicy::cycles($from, $end) as $boundary) {
                    $date = $boundary->format('Y-m-d');
                    $this->expireThrough($employee, $type, $entries, $date);
                    if ($entries->isNotEmpty() && $type->carryover_month === (int) $boundary->format('n') && $entries->firstWhere('transaction_key', "carryover:{$date}") === null) {
                        $this->carryOver($employee, $type, $entries, $boundary);
                    }
                    if (LeavePolicy::accruesOn($type->accrual_frequency, $boundary)
                        && $entries->firstWhere('transaction_key', "accrual:{$date}") === null
                        && $this->eligible($employee, $type, $date)) {
                        $units = (int) $type->accrual_units;
                        $this->append($employee, $type, $entries, "accrual:{$date}", 'accrual', $date, $units, 'Scheduled accrual.', credit: $units);
                    }
                }
            }
        }

        $this->expireThrough($employee, $type, $entries, $through);
    }

    /** @param Entries $entries */
    private function carryOver(Employee $employee, LeaveType $type, Collection $entries, DateTimeImmutable $boundary): void
    {
        $date = $boundary->format('Y-m-d');
        $allocations = [];
        foreach ($this->lots($entries) as $id => $lot) {
            if ($lot['remaining'] > 0 && $lot['entry']->effective_on->toDateString() < $date) {
                $allocations[$id] = -$lot['remaining'];
            }
        }
        $remaining = -array_sum($allocations);
        $carried = min($remaining, (int) $type->carryover_limit_units);
        if ($remaining > 0) {
            $this->append($employee, $type, $entries, "close:{$date}", 'expiry', $date, -$remaining, 'Prior period closed.',
                credit: -$remaining, allocations: $allocations);
        }
        $expires = $type->carryover_expiry_days ? $boundary->modify("+{$type->carryover_expiry_days} days")->format('Y-m-d') : null;
        $this->append($employee, $type, $entries, "carryover:{$date}", 'carryover', $date, $carried, 'Carryover from the prior period.',
            credit: $carried, expiresOn: $expires);
    }

    /** @param Entries $entries */
    private function expireThrough(Employee $employee, LeaveType $type, Collection $entries, string $through): void
    {
        $due = [];
        foreach ($this->lots($entries) as $lot) {
            $expires = $lot['entry']->expires_on?->toDateString();
            if ($lot['remaining'] > 0 && $expires !== null && $expires <= $through) {
                $due[] = $expires;
            }
        }

        sort($due);
        foreach (array_unique($due) as $expires) {
            $date = max($expires, $entries->last()?->effective_on->toDateString() ?? $expires);
            $this->expire($employee, $type, $entries, $date, "expiry:{$expires}");
        }
    }

    /** @param Entries $entries */
    private function expire(Employee $employee, LeaveType $type, Collection $entries, string $on, string $key): void
    {
        $closedBefore = $entries->last(fn (LeaveBalanceEntry $entry): bool => $entry->kind === 'carryover')?->effective_on->toDateString();
        $allocations = [];
        foreach ($this->lots($entries) as $id => $lot) {
            $credit = $lot['entry'];
            $expires = $credit->expires_on?->toDateString();
            if ($lot['remaining'] > 0 && (($expires !== null && $expires <= $on)
                || ($closedBefore !== null && $credit->effective_on->toDateString() < $closedBefore))) {
                $allocations[$id] = -$lot['remaining'];
            }
        }
        if ($allocations !== []) {
            $units = -array_sum($allocations);
            $this->append($employee, $type, $entries, $key, 'expiry', $on, -$units, 'Unused leave expired.',
                credit: -$units, allocations: $allocations);
        }
    }

    private function eligible(Employee $employee, LeaveType $type, string $on): bool
    {
        if ($employee->status !== Employee::ACTIVE || ($employee->hire_date !== null && $employee->hire_date->toDateString() > $on)) {
            return false;
        }
        if ($type->minimum_service_days !== null && ($employee->hire_date === null
            || $employee->hire_date->copy()->addDays($type->minimum_service_days)->toDateString() > $on)) {
            return false;
        }
        if ($type->employment_classification_id === null) {
            return true;
        }

        $assignment = $this->employmentHistory->assignmentAt($employee, $on);

        return ($assignment === null ? $employee->employment_classification_id : $assignment->employment_classification_id)
            === $type->employment_classification_id;
    }

    /**
     * Use the earliest expiry first and preserve posting order within each expiry.
     *
     * @param  Entries  $entries
     * @return array<int, int>
     */
    private function allocate(Collection $entries, int $units): array
    {
        $lots = $this->lots($entries);
        uasort($lots, fn (array $a, array $b): int => ($a['entry']->expires_on?->toDateString() ?? '9999-12-31')
            <=> ($b['entry']->expires_on?->toDateString() ?? '9999-12-31'));

        $allocations = [];
        foreach ($lots as $id => $lot) {
            $use = min($units, $lot['remaining']);
            if ($use > 0) {
                $allocations[$id] = -$use;
                $units -= $use;
            }
            if ($units === 0) {
                return $allocations;
            }
        }

        throw ValidationException::withMessages(['days' => 'There is insufficient available leave in this bank.']);
    }

    /**
     * @param  Entries  $entries
     * @return array<int, Lot>
     */
    private function lots(Collection $entries): array
    {
        $lots = [];
        foreach ($entries as $entry) {
            if ($entry->credit_units > 0) {
                $lots[$entry->id] = ['entry' => $entry, 'remaining' => $entry->credit_units];
            }
            foreach ($entry->allocations as $id => $units) {
                if (! isset($lots[$id])) {
                    throw new LogicException('A leave movement references a missing credit.');
                }
                $lots[$id]['remaining'] += $units;
            }
        }

        return $lots;
    }

    /**
     * @param  Entries  $entries
     * @param  array<int, int>  $allocations
     */
    private function append(Employee $employee, LeaveType $type, Collection $entries, string $key, string $kind, string $on, int $units, string $reason,
        int $credit = 0, int $consumed = 0, int $reserved = 0, array $allocations = [], ?int $actorId = null, ?string $expiresOn = null): LeaveBalanceEntry
    {
        $entry = LeaveBalanceEntry::query()->create([
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'created_by' => $actorId,
            'transaction_key' => $key,
            'kind' => $kind,
            'effective_on' => $on,
            'expires_on' => $expiresOn,
            'quantity_units' => $units,
            'credit_units' => $credit,
            'consumed_units' => $consumed,
            'reserved_units' => $reserved,
            'allocations' => $allocations,
            'reason' => $reason,
        ]);
        $entries->push($entry);

        return $entry;
    }

    /**
     * @template T
     *
     * @param  callable(Employee, LeaveType, Entries): T  $action
     * @return T
     */
    private function transact(Employee $employee, LeaveType $type, callable $action): mixed
    {
        $company = Company::current();
        abort_unless($employee->company_id === $company->id && $type->company_id === $company->id, 404);

        return DB::transaction(function () use ($company, $employee, $type, $action): mixed {
            $type = LeaveType::query()->where('company_id', $company->id)->sharedLock()->findOrFail($type->id);
            $employee = Employee::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($employee->id);
            $entries = LeaveBalanceEntry::query()->where('company_id', $company->id)->where('employee_id', $employee->id)
                ->where('leave_type_id', $type->id)->orderBy('id')->get();

            return $action($employee, $type, $entries);
        }, attempts: 3);
    }

    private function key(string $kind, string $externalId): string
    {
        return $kind.':'.sha1($externalId);
    }

    private function require(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
