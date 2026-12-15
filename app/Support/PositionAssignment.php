<?php

namespace App\Support;

use App\Models\Company;
use App\Models\JobPosition;
use Illuminate\Validation\ValidationException;

class PositionAssignment
{
    public function requireForActivation(?int $positionId, ?int $departmentId): JobPosition
    {
        $company = Company::current();
        $position = $positionId === null ? null : JobPosition::query()->find($positionId);
        abort_if($position !== null && $position->company_id !== $company->id, 404);

        $assignable = $position === null || $departmentId === null ? null : JobPosition::query()
            ->assignableTo($company, $departmentId)->whereKey($position->id)->first();

        if ($assignable === null) {
            throw ValidationException::withMessages(['job_position_id' => 'Select an active position in the employee’s department.']);
        }

        return $assignable;
    }
}
