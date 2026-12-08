<?php

namespace Database\Seeders;

use App\Auth\PermissionSynchronizer;
use App\Purchasing\Enums\ApprovalDocumentType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The default approval matrix for purchase requests and purchase orders. Runs from the
 * approval_rules migration so a fresh install works; skips any document type that already
 * has active rules, so it never overwrites a matrix an administrator has edited.
 */
class DefaultApprovalMatrixSeeder extends Seeder
{
    /**
     * Amount bands (VAT inclusive) and the approver role key of each step.
     *
     * @var list<array{min: string, max: string|null, roles: list<string>}>
     */
    public const array BANDS = [
        ['min' => '0', 'max' => '50000', 'roles' => ['department_head']],
        ['min' => '50000.01', 'max' => '1000000', 'roles' => ['department_head', 'ops_head']],
        ['min' => '1000000.01', 'max' => null, 'roles' => ['ops_head', 'finance']],
    ];

    public function run(): void
    {
        $companyId = DB::table('companies')->orderBy('id')->value('id');

        if ($companyId === null) {
            return;
        }

        $roleKeys = array_values(array_unique(array_merge(...array_column(self::BANDS, 'roles'))));
        $roleIds = DB::table('roles')->whereIn('key', $roleKeys)->pluck('id', 'key');

        if ($roleIds->count() < count($roleKeys)) {
            (new PermissionSynchronizer)->sync();
            $roleIds = DB::table('roles')->whereIn('key', $roleKeys)->pluck('id', 'key');
        }

        $now = now();

        foreach (ApprovalDocumentType::matrixTypes() as $type) {
            $exists = DB::table('approval_rules')
                ->where('company_id', $companyId)
                ->where('document_type', $type->value)
                ->where('status', 'active')
                ->exists();

            if ($exists) {
                continue;
            }

            $rows = [];

            foreach (self::BANDS as $band) {
                foreach ($band['roles'] as $position => $roleKey) {
                    $rows[] = [
                        'company_id' => $companyId,
                        'document_type' => $type->value,
                        'department_id' => null,
                        'min_amount' => $band['min'],
                        'max_amount' => $band['max'],
                        'step' => $position + 1,
                        'approver_role_id' => $roleIds[$roleKey],
                        'status' => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            DB::table('approval_rules')->insert($rows);
        }
    }
}
