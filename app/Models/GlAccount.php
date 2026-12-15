<?php

namespace App\Models;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\NormalBalance;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * An account in the company's chart. The code is digits only (up to 10), unique per company and locked after the
 * first journal line; the name can always change. Headers group accounts and cannot be posted to.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property AccountType $type
 * @property NormalBalance $normal_balance
 * @property int|null $parent_id
 * @property bool $is_header
 * @property bool $is_control
 * @property AccountStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read GlAccount|null $parent
 */
#[Fillable(['company_id', 'code', 'name', 'type', 'normal_balance', 'parent_id', 'is_header', 'is_control', 'status'])]
class GlAccount extends Model
{
    public const string CODE_PATTERN = '/^\d{1,10}$/';

    /** Postable: active and not a header. Needs-review and archived accounts block Post to GL. */
    public function isPostable(): bool
    {
        return $this->status === AccountStatus::Active && ! $this->is_header;
    }

    public function label(): string
    {
        return "{$this->code} {$this->name}";
    }

    /**
     * True once any journal line (inventory or purchasing) uses the account, by id or by code.
     *
     * @param  list<string>|null  $statuses  journal statuses to count (null: any)
     */
    public function hasJournalLines(?array $statuses = null): bool
    {
        if (DB::table('gl_journal_lines')->where('company_id', $this->company_id)->where('account_id', $this->id)->exists()) {
            return true;
        }

        foreach (['inventory_journal_entries', 'purchase_journal_entries'] as $table) {
            $exists = DB::table($table)
                ->where('company_id', $this->company_id)
                ->when($statuses !== null, fn ($query) => $query->whereIn('status', $statuses))
                ->where(fn ($query) => $query
                    ->where('debit_account_id', $this->id)
                    ->orWhere('credit_account_id', $this->id)
                    ->orWhere('debit_account', $this->code)
                    ->orWhere('credit_account', $this->code))
                ->exists();

            if ($exists) {
                return true;
            }
        }

        return false;
    }

    /** Child code should start with the parent's code without its trailing zeros (1500 → 15xx); a warning only. */
    public static function prefixWarning(string $code, ?self $parent): ?string
    {
        if ($parent === null) {
            return null;
        }

        $prefix = rtrim($parent->code, '0');

        return $prefix === '' || str_starts_with($code, $prefix) && $code !== $parent->code
            ? null
            : "Code {$code} does not start with its parent's code {$parent->code}. Saved anyway; check the numbering.";
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<GlAccount, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<AccountRoleMapping, $this> */
    public function mappings(): HasMany
    {
        return $this->hasMany(AccountRoleMapping::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'type' => AccountType::class,
            'normal_balance' => NormalBalance::class,
            'parent_id' => 'integer',
            'is_header' => 'boolean',
            'is_control' => 'boolean',
            'status' => AccountStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
