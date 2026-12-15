<?php

namespace App\Models;

use App\Accounting\Enums\MappingScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which account a system role posts to: the company default (scope_id 0) or an override per item category,
 * reason code or warehouse.
 *
 * @property int $id
 * @property int $company_id
 * @property string $role
 * @property MappingScope $scope_type
 * @property int $scope_id
 * @property int $gl_account_id
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read GlAccount $account
 */
#[Fillable(['company_id', 'role', 'scope_type', 'scope_id', 'gl_account_id', 'updated_by'])]
class AccountRoleMapping extends Model
{
    /** @return BelongsTo<GlAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'scope_type' => MappingScope::class,
            'scope_id' => 'integer',
            'gl_account_id' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
