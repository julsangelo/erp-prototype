<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\BankAccountStatus;
use App\Models\AccountingSetting;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Bank accounts: validation and saving. A bank account posts to its own postable asset account under the 1010
 * Cash in bank header; no two bank accounts share one. The default bank account (accounting_settings) cannot be
 * archived.
 *
 * @phpstan-type BankData array{code: string, name: string, bank_name: string, account_number: string, currency: string, gl_account_id: int, next_check_no: int|null, status: string, is_default: bool}
 */
class BankAccounts
{
    public const string CASH_IN_BANK = '1010';

    /**
     * Postable asset accounts under 1010 Cash in bank (any depth).
     *
     * @return list<GlAccount>
     */
    public function glOptions(): array
    {
        $accounts = GlAccount::query()->where('company_id', Company::current()->id)->orderBy('code')->get();
        $byId = $accounts->keyBy('id');

        return array_values($accounts->filter(fn (GlAccount $account): bool => $account->isPostable()
            && $account->type === AccountType::Asset
            && $this->underCashInBank($account, $byId->all()))->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return BankData
     */
    public function validate(array $input, ?BankAccount $existing = null): array
    {
        $companyId = Company::current()->id;
        $input['code'] = is_string($input['code'] ?? null) ? mb_strtoupper(trim($input['code'])) : ($input['code'] ?? null);
        $data = Validator::make($input, [
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9][A-Z0-9-]*$/'],
            'name' => ['required', 'string', 'max:120'],
            'bank_name' => ['required', 'string', 'max:120'],
            'account_number' => ['required', 'string', 'max:40'],
            'currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'gl_account_id' => ['required', 'integer'],
            'next_check_no' => ['nullable', 'integer', 'min:1', 'max:4000000000'],
            'status' => ['nullable', Rule::enum(BankAccountStatus::class)],
            'is_default' => ['nullable', 'boolean'],
        ], [
            'code.required' => 'Enter a code, e.g. BDO-CA.',
            'code.regex' => 'Use letters, digits and dashes for the code, e.g. BDO-CA.',
            'name.required' => 'Enter the account name.',
            'bank_name.required' => 'Enter the bank.',
            'account_number.required' => 'Enter the account number.',
            'currency.*' => 'Enter a three-letter currency code, e.g. PHP.',
            'gl_account_id.*' => 'Choose the GL account (a sub-account of 1010 Cash in bank).',
            'next_check_no.*' => 'Enter the next check number as a whole number, or leave it blank.',
        ])->validate();

        $errors = [];
        $code = (string) $data['code'];
        $duplicate = BankAccount::query()->where('company_id', $companyId)->whereRaw('upper(code) = ?', [$code])
            ->when($existing !== null, fn ($query) => $query->whereKeyNot($existing?->id))->exists();

        if ($duplicate) {
            $errors['code'] = "Bank account code {$code} is already used.";
        }

        $account = GlAccount::query()->where('company_id', $companyId)->find((int) $data['gl_account_id']);
        $options = array_map(fn (GlAccount $option): int => $option->id, $this->glOptions());

        if (! $account instanceof GlAccount || ! in_array($account->id, $options, true)) {
            $errors['gl_account_id'] = 'The GL account must be a postable asset account under 1010 Cash in bank, e.g. 1011.';
        } else {
            $taken = BankAccount::query()->where('company_id', $companyId)->where('gl_account_id', $account->id)
                ->when($existing !== null, fn ($query) => $query->whereKeyNot($existing?->id))->value('code');

            if (is_string($taken)) {
                $errors['gl_account_id'] = "Account {$account->code} is already used by bank account {$taken}. Each bank account needs its own sub-account.";
            }
        }

        $status = BankAccountStatus::tryFrom((string) ($data['status'] ?? '')) ?? BankAccountStatus::Active;
        $isDefault = (bool) ($data['is_default'] ?? false);

        if ($status === BankAccountStatus::Archived && ($isDefault || ($existing !== null && AccountingSetting::forCompany($companyId)->default_bank_account_id === $existing->id))) {
            $errors['status'] = 'The default bank account cannot be archived. Make another bank account the default first.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'code' => $code,
            'name' => trim((string) $data['name']),
            'bank_name' => trim((string) $data['bank_name']),
            'account_number' => trim((string) $data['account_number']),
            'currency' => mb_strtoupper((string) ($data['currency'] ?? 'PHP')) ?: 'PHP',
            'gl_account_id' => (int) $data['gl_account_id'],
            'next_check_no' => isset($data['next_check_no']) ? (int) $data['next_check_no'] : null,
            'status' => $status->value,
            'is_default' => $isDefault,
        ];
    }

    /** @param  BankData  $data */
    public function save(?BankAccount $bank, array $data, User $by): BankAccount
    {
        return DB::transaction(function () use ($bank, $data, $by): BankAccount {
            $companyId = Company::current()->id;
            $settings = AccountingSetting::query()->whereKey(AccountingSetting::forCompany($companyId)->id)->lockForUpdate()->firstOrFail();
            $bank ??= new BankAccount(['company_id' => $companyId]);
            $isNew = ! $bank->exists;
            $bank->fill([
                'code' => $data['code'],
                'name' => $data['name'],
                'bank_name' => $data['bank_name'],
                'account_number' => $data['account_number'],
                'currency' => $data['currency'],
                'gl_account_id' => $data['gl_account_id'],
                'next_check_no' => $data['next_check_no'],
                'status' => $data['status'],
            ]);
            $bank->company_id = $companyId;

            if ($isNew) {
                $bank->created_by = $by->id;
            }

            $bank->updated_by = $by->id;
            $bank->save();

            if ($data['is_default'] && $settings->default_bank_account_id !== $bank->id) {
                $settings->default_bank_account_id = $bank->id;
                $settings->save();
            } elseif (! $data['is_default'] && $settings->default_bank_account_id === $bank->id) {
                $settings->default_bank_account_id = null;
                $settings->save();
            }

            ActivityLogger::record($isNew ? 'accounting.bank_account.created' : 'accounting.bank_account.updated', $bank, ($isNew ? 'Added' : 'Updated')." bank account {$bank->code}.");

            return $bank;
        }, attempts: 3);
    }

    /** @param  array<int, GlAccount>  $byId */
    private function underCashInBank(GlAccount $account, array $byId): bool
    {
        $parentId = $account->parent_id;

        for ($depth = 0; $parentId !== null && $depth < 10; $depth++) {
            $parent = $byId[$parentId] ?? null;

            if ($parent === null) {
                return false;
            }

            if ($parent->code === self::CASH_IN_BANK) {
                return true;
            }

            $parentId = $parent->parent_id;
        }

        return false;
    }
}
