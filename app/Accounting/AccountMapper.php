<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\MappingScope;
use App\Models\AccountRoleMapping;
use App\Models\GlAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The one write path for account_role_mappings. Refuses accounts of the wrong type, headers and archived
 * accounts ("<role> needs a postable <type> account."). Category and reason code overrides are mirrored into the
 * legacy item_categories columns and reason_codes.gl_account (kept in step, never read) so the phase 3 check that
 * every mapping matches can pass.
 */
class AccountMapper
{
    /** Error message when the account cannot take the role, else null. */
    public function refusal(string $role, GlAccount $account): ?string
    {
        $definition = AccountRoles::get($role);

        return $account->is_header || $account->status === AccountStatus::Archived || ! $definition->accepts($account->type)
            ? $definition->refusal()
            : null;
    }

    /**
     * Map (or with null, unmap) a role in a scope. $check false skips the type check (legacy sync and migration copy
     * today's codes as they are).
     */
    public function set(int $companyId, string $role, MappingScope $scope, int $scopeId, ?GlAccount $account, ?int $actorId = null, bool $check = true, bool $mirror = true): void
    {
        $definition = AccountRoles::get($role);

        if (! $definition->overridableBy($scope)) {
            throw new AccountingException("{$definition->key} cannot be overridden per {$scope->label()}.", 'role');
        }

        $scopeId = $scope === MappingScope::Company ? 0 : $scopeId;
        $keys = ['company_id' => $companyId, 'role' => $definition->key, 'scope_type' => $scope, 'scope_id' => $scopeId];

        if ($account === null) {
            AccountRoleMapping::query()->where($keys)->delete();
        } else {
            if ($account->company_id !== $companyId) {
                throw new AccountingException('Choose an account from this company\'s chart.', 'gl_account_id');
            }

            if ($check && ($refusal = $this->refusal($definition->key, $account)) !== null) {
                throw new AccountingException($refusal, 'gl_account_id');
            }

            AccountRoleMapping::query()->updateOrCreate($keys, ['gl_account_id' => $account->id, 'updated_by' => $actorId]);
        }

        if ($mirror) {
            $this->mirror($definition, $scope, $scopeId, $account?->code);
        }

        LegacyReview::settle($companyId, $definition->key, $scope, $scopeId);
    }

    private function mirror(RoleDefinition $role, MappingScope $scope, int $scopeId, ?string $code): void
    {
        if ($scope === MappingScope::ItemCategory && $role->categoryColumn !== null && Schema::hasColumn('item_categories', $role->categoryColumn)) {
            DB::table('item_categories')->where('id', $scopeId)->update([$role->categoryColumn => $code]);
        }

        if ($scope === MappingScope::ReasonCode && Schema::hasColumn('reason_codes', 'gl_account')) {
            $affects = DB::table('reason_codes')->where('id', $scopeId)->value('affects');

            if (ChartBootstrapper::reasonRole((string) $affects) === $role->key) {
                DB::table('reason_codes')->where('id', $scopeId)->update(['gl_account' => $code]);
            }
        }
    }
}
