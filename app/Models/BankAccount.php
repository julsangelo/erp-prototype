<?php

namespace App\Models;

use App\Accounting\Enums\BankAccountStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A company bank account. It posts to its own postable asset account under the 1010 Cash in bank header (1011,
 * 1012, …). Settings › Accounting settings manages them; AccountingJournal::record() takes one as a debit or credit
 * side. next_check_no is kept for check printing (Accounts payable).
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $bank_name
 * @property string $account_number
 * @property string $currency
 * @property int $gl_account_id
 * @property int|null $next_check_no
 * @property BankAccountStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read GlAccount $account
 */
#[Fillable(['company_id', 'code', 'name', 'bank_name', 'account_number', 'currency', 'gl_account_id', 'next_check_no', 'status'])]
class BankAccount extends Model
{
    /** @return BelongsTo<GlAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    /** "••1234": the last four characters of the account number, for lists. */
    public function maskedNumber(): string
    {
        $digits = preg_replace('/\s+/', '', $this->account_number) ?? '';

        return '••'.mb_substr($digits, -4);
    }

    public function isActive(): bool
    {
        return $this->status === BankAccountStatus::Active;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'gl_account_id' => 'integer',
            'next_check_no' => 'integer',
            'status' => BankAccountStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
