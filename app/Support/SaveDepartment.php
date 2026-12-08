<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveDepartment
{
    /** @param array{code?: string, name?: string, status?: RecordStatus} $attributes */
    public function save(?Department $department, array $attributes, ?User $actor, bool $fromHr = false): void
    {
        $company = Company::current();

        try {
            DB::transaction(function () use ($department, $attributes, $actor, $fromHr, $company): void {
                $record = $department === null
                    ? new Department
                    : Department::query()->where('company_id', $company->id)->whereKey($department->id)->lockForUpdate()->firstOrFail();
                $before = $record->exists ? $record->toOption() : null;

                $record->fill($attributes);
                if ($before === null) {
                    $record->company_id = $company->id;
                    $record->created_by = $actor?->id;
                }
                $record->updated_by = $actor?->id;
                $record->save();

                $after = $record->toOption();
                if ($before !== $after) {
                    $event = $before === null ? 'department.created' : 'department.updated';
                    $description = $before === null ? 'Created' : 'Updated';
                    ActivityLogger::record($fromHr ? 'hr.'.$event : $event, $record, "{$description} department {$record->code}.",
                        $before === null ? ['after' => $after] : ['before' => $before, 'after' => $after]);
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Another department already uses this code.']);
        }
    }
}
