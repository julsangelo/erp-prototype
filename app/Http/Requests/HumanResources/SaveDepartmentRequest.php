<?php

namespace App\Http\Requests\HumanResources;

use App\Http\Requests\Purchasing\SaveDepartmentRequest as PurchasingSaveDepartmentRequest;
use App\Models\Company;
use App\Models\Department;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Unique;

class SaveDepartmentRequest extends PurchasingSaveDepartmentRequest
{
    public function authorize(): bool
    {
        Gate::authorize('hr.organization.manage');

        $department = $this->route('department');
        abort_if($department instanceof Department && $department->company_id !== Company::current()->id, 404);

        return true;
    }

    /** @return array<string, list<string|Unique|Enum>> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(RecordStatus::class)],
            'company_id' => ['missing'],
            'created_by' => ['missing'],
            'updated_by' => ['missing'],
        ] + parent::rules();
    }
}
