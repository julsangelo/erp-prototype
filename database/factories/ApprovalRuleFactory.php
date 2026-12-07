<?php

namespace Database\Factories;

use App\Models\ApprovalRule;
use App\Models\Company;
use App\Models\Role;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApprovalRule>
 */
class ApprovalRuleFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'document_type' => ApprovalDocumentType::PurchaseOrder,
            'department_id' => null,
            'min_amount' => '0',
            'max_amount' => null,
            'step' => 1,
            'approver_role_id' => fn (): int => Role::forKey('department_head')->id,
            'status' => RecordStatus::Active,
        ];
    }
}
