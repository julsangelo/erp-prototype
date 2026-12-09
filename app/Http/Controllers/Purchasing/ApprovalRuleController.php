<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\UpdateApprovalRulesRequest;
use App\Models\ApprovalRule;
use App\Models\Company;
use App\Models\Department;
use App\Models\PurchasingSetting;
use App\Models\User;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ApprovalRuleController extends Controller
{
    public const string MATRIX_OFF_MESSAGE = 'The approval matrix is switched off in Purchasing settings. Turn it on before editing approval rules.';

    /**
     * Replace the approval matrix of one document type. Old rules are archived, never deleted.
     */
    public function update(UpdateApprovalRulesRequest $request): RedirectResponse
    {
        if (! PurchasingSetting::current()->enabled(PurchasingFeature::ApprovalMatrix)) {
            throw ValidationException::withMessages([
                'bands' => self::MATRIX_OFF_MESSAGE,
            ]);
        }

        $type = $request->documentType();
        $actor = $request->user();
        $companyId = Company::current()->id;

        DB::transaction(function () use ($request, $type, $actor, $companyId): void {
            $current = ApprovalRule::query()
                ->where('company_id', $companyId)
                ->where('document_type', $type)
                ->where('status', RecordStatus::Active)
                ->lockForUpdate();
            $before = $this->snapshot($type->value);
            $bands = $request->bands();
            foreach ($bands as $index => $band) {
                if ($band['department_id'] === null) {
                    continue;
                }

                $department = Department::query()->where('company_id', $companyId)
                    ->whereKey($band['department_id'])->lockForUpdate()->first();
                if ($department?->status === RecordStatus::Active) {
                    continue;
                }

                $existingBand = (clone $current)->where('department_id', $band['department_id'])
                    ->where('min_amount', $band['min_amount'])->where('max_amount', $band['max_amount'])->first();
                if ($department === null || $existingBand === null) {
                    throw ValidationException::withMessages(["bands.{$index}.department_id" => 'Choose an active department.']);
                }
            }

            $current->update(['status' => RecordStatus::Archived->value, 'updated_at' => now()]);

            foreach ($bands as $band) {
                foreach ($band['approvers'] as $position => $approver) {
                    $rule = new ApprovalRule([
                        'document_type' => $type,
                        'department_id' => $band['department_id'],
                        'min_amount' => $band['min_amount'],
                        'max_amount' => $band['max_amount'],
                        'step' => $position + 1,
                        'approver_type' => $approver['type'],
                        'approver_role_id' => $approver['role_id'],
                        'approver_user_id' => $approver['user_id'],
                        'fallback_role_id' => $approver['fallback_role_id'],
                        'status' => RecordStatus::Active,
                    ]);
                    $rule->company_id = $companyId;
                    $rule->created_by = $actor instanceof User ? $actor->id : null;
                    $rule->save();
                }
            }

            $after = $this->snapshot($type->value);

            if ($before !== $after) {
                ActivityLogger::record('purchasing.approval_matrix.updated', PurchasingSetting::current(), "Updated the approval matrix for {$type->pluralLabel()}.", [
                    'document_type' => $type->value,
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', "Approval matrix for {$type->pluralLabel()} saved.");

        return to_route('purchasing.settings.edit');
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(string $type): array
    {
        foreach (PurchasingSettingsController::approvalMatrix() as $matrix) {
            if ($matrix['document_type'] === $type) {
                return $matrix['bands'];
            }
        }

        return [];
    }
}
