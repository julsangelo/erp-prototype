<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\LedgerMode;
use App\Accounting\Enums\MappingScope;
use App\Inventory\Enums\BusinessProfile;
use App\Inventory\Enums\ReasonAffects;
use App\Models\AccountingSetting;
use App\Models\AccountRoleMapping;
use App\Models\Company;
use App\Models\GlAccount;
use App\Purchasing\Enums\PurchasingProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seeds charts and migrates today's account codes into them. Every step is idempotent: it adds what is missing
 * and never deletes, renames or re-maps what is already there. Amounts, dates, codes and statuses of journal
 * lines are never touched; only their empty account ids are filled.
 *
 * @phpstan-type MigrationStats array{accounts_added: int, imported: int, mappings_added: int, lines_linked: int}
 */
class ChartBootstrapper
{
    /** Roles that had a hard-coded code before the chart existed; existing companies keep that code. */
    /** Labels of settingsJson() entries, in the same order. */
    private const array SETTINGS_SOURCES = ['Inventory settings', 'Purchasing settings'];

    private const array LEGACY_ROLES = [
        'inventory', 'cogs', 'grni', 'adjustment', 'loss', 'wip', 'opening_balance', 'write_down', 'write_down_allowance',
        'dropship_clearing', 'accrued_landed_cost', 'ppv', 'material_usage', 'yield_scrap', 'labour_efficiency', 'overhead',
        'production_variance', 'standard_revaluation', 'applied_labour', 'applied_overhead', 'ap', 'input_vat', 'ewt_payable',
        'asset_clearing',
    ];

    private const array JOURNAL_TABLES = ['inventory_journal_entries', 'purchase_journal_entries'];

    /**
     * The whole code migration for one company: seed the profile chart, import every code in use, copy today's
     * overrides into mappings and link journal lines to their accounts.
     *
     * $existing: the company posted before the chart existed, so roles keep today's codes (1150 even for a Retail
     * profile) and every code in config is imported. A new company gets the profile's defaults instead.
     *
     * @return MigrationStats
     */
    public function migrateCompany(Company $company, LedgerMode $mode = LedgerMode::ExternalCsv, bool $existing = true): array
    {
        return DB::transaction(function () use ($company, $mode, $existing): array {
            $companyId = $company->id;
            $settings = AccountingSetting::forCompany($companyId, $mode);
            $profile = $this->profile($companyId);
            $stats = ['accounts_added' => $this->seedProfile($companyId, $profile), 'imported' => 0, 'mappings_added' => 0, 'lines_linked' => 0];
            $before = GlAccount::query()->where('company_id', $companyId)->count();

            foreach ($this->legacyCodes($companyId, $existing) as $code) {
                $this->ensureAccount($companyId, $code);
            }

            $stats['imported'] = GlAccount::query()->where('company_id', $companyId)->count() - $before;
            $stats['mappings_added'] += $this->companyMappings($companyId, $profile, $existing);
            $stats['mappings_added'] += $this->categoryMappings($companyId);
            $stats['mappings_added'] += $this->reasonMappings($companyId);
            $stats['lines_linked'] = $this->backfill($companyId);

            if ($settings->chart_seeded_at === null) {
                $settings->forceFill(['chart_profile' => $profile->value, 'chart_seeded_at' => now()])->save();
            }

            return $stats;
        }, attempts: 3);
    }

    /** Seeds a brand-new company's chart (built-in ledger) when it has none yet. */
    public function ensureForCompany(Company $company): void
    {
        if (! GlAccount::query()->where('company_id', $company->id)->exists()) {
            $this->migrateCompany($company, LedgerMode::BuiltIn, existing: false);
        }
    }

    /**
     * "Load default chart" / "Add missing accounts for <profile>": adds the profile's accounts that are missing and
     * maps roles that have no account yet. Never deletes or renames. Returns the number of accounts added.
     */
    public function loadProfile(int $companyId, PurchasingProfile $profile): int
    {
        return DB::transaction(function () use ($companyId, $profile): int {
            $added = $this->seedProfile($companyId, $profile);
            $this->companyMappings($companyId, $profile, existing: false);
            AccountingSetting::forCompany($companyId)->forceFill(['chart_profile' => $profile->value, 'chart_seeded_at' => now()])->save();

            return $added;
        }, attempts: 3);
    }

    /** Accounts of the profile chart that are missing, parents first. Returns the number added. */
    public function seedProfile(int $companyId, PurchasingProfile $profile): int
    {
        $existing = GlAccount::query()->where('company_id', $companyId)->pluck('id', 'code')->all();
        $added = 0;

        foreach (DefaultChart::for($profile) as $row) {
            if (isset($existing[$row['code']])) {
                continue;
            }

            $account = new GlAccount([
                'company_id' => $companyId,
                'code' => $row['code'],
                'name' => $row['name'],
                'type' => $row['type'],
                'normal_balance' => $row['normal_balance'],
                'parent_id' => $row['parent'] !== null ? ($existing[$row['parent']] ?? null) : null,
                'is_header' => $row['is_header'],
                'is_control' => $row['is_control'],
                'status' => AccountStatus::Active,
            ]);
            $account->save();
            $existing[$row['code']] = $account->id;
            $added++;
        }

        return $added;
    }

    /**
     * The account for a code, created when missing: named from config or any profile chart when known (active),
     * else "Imported <code>" with the type guessed from the first digit (needs review). Null for codes that are
     * not digits only (up to 10), which cannot be accounts.
     */
    public function ensureAccount(int $companyId, string $code): ?GlAccount
    {
        $code = trim($code);

        if (preg_match(GlAccount::CODE_PATTERN, $code) !== 1) {
            return null;
        }

        $account = GlAccount::query()->where('company_id', $companyId)->where('code', $code)->first();

        if ($account !== null) {
            return $account;
        }

        $known = DefaultChart::known($code);
        $configured = config("inventory.accounts.{$code}");
        $type = $known['type'] ?? AccountType::guessFromCode($code);
        $isKnown = $known !== null || is_string($configured);

        $account = new GlAccount([
            'company_id' => $companyId,
            'code' => $code,
            'name' => is_string($configured) ? $configured : ($known['name'] ?? "Imported {$code}"),
            'type' => $type,
            'normal_balance' => $known['normal_balance'] ?? $type->normalBalance(),
            'is_header' => false,
            'is_control' => false,
            'status' => $isKnown ? AccountStatus::Active : AccountStatus::NeedsReview,
        ]);
        $account->save();

        return $account;
    }

    /** Fills empty debit/credit account ids of journal lines by code. Returns the number of ids filled. */
    public function backfill(int $companyId): int
    {
        $accounts = GlAccount::query()->where('company_id', $companyId)->pluck('id', 'code')->all();
        $linked = 0;

        foreach (self::JOURNAL_TABLES as $table) {
            foreach (['debit', 'credit'] as $side) {
                $codes = DB::table($table)->where('company_id', $companyId)->whereNull("{$side}_account_id")->distinct()->pluck("{$side}_account");

                foreach ($codes as $code) {
                    $id = $accounts[(string) $code] ?? null;

                    if ($id !== null) {
                        $linked += DB::table($table)
                            ->where('company_id', $companyId)
                            ->where("{$side}_account", $code)
                            ->whereNull("{$side}_account_id")
                            ->update(["{$side}_account_id" => $id]);
                    }
                }
            }
        }

        return $linked;
    }

    /** Business profile of the company, from Purchasing settings (else Inventory settings), without creating rows. */
    public function profile(int $companyId): PurchasingProfile
    {
        $purchasing = DB::table('purchasing_settings')->where('company_id', $companyId)->value('business_profile');
        $inventory = DB::table('inventory_settings')->where('company_id', $companyId)->value('business_profile');

        return PurchasingProfile::tryFrom(is_string($purchasing) ? $purchasing : '')
            ?? PurchasingProfile::tryFrom(is_string($inventory) ? $inventory : '')
            ?? PurchasingProfile::from(BusinessProfile::Manufacturing->value);
    }

    /**
     * Every code in use today, deduplicated.
     *
     * @return list<string>
     */
    private function legacyCodes(int $companyId, bool $existing): array
    {
        $codes = [];

        if ($existing) {
            foreach (array_keys((array) config('inventory.accounts', [])) as $code) {
                $codes[] = (string) $code;
            }

            foreach ((array) config('inventory.variance_accounts', []) as $code) {
                $codes[] = is_scalar($code) ? (string) $code : '';
            }

            foreach (self::LEGACY_ROLES as $role) {
                $codes[] = AccountRoles::get($role)->defaultCode;
            }

            // A new company's settings only repeat the defaults; its real overrides are imported with the mappings.
            foreach ($this->settingsJson($companyId) as $json) {
                foreach ($json as $code) {
                    $codes[] = $code;
                }
            }
        }

        foreach (AccountRoles::all() as $role) {
            if ($role->categoryColumn !== null && Schema::hasColumn('item_categories', $role->categoryColumn)) {
                $values = DB::table('item_categories')->where('company_id', $companyId)->whereNotNull($role->categoryColumn)->distinct()->pluck($role->categoryColumn);
                $codes = [...$codes, ...$values->map(fn ($code): string => (string) $code)->all()];
            }
        }

        if (Schema::hasColumn('reason_codes', 'gl_account')) {
            $reasons = DB::table('reason_codes')->where('company_id', $companyId)->whereNotNull('gl_account')->distinct()->pluck('gl_account');
            $codes = [...$codes, ...$reasons->map(fn ($code): string => (string) $code)->all()];
        }

        foreach (self::JOURNAL_TABLES as $table) {
            foreach (['debit_account', 'credit_account'] as $column) {
                $values = DB::table($table)->where('company_id', $companyId)->distinct()->pluck($column);
                $codes = [...$codes, ...$values->map(fn ($code): string => (string) $code)->all()];
            }
        }

        $codes = array_map('trim', $codes);

        return array_values(array_unique(array_filter($codes, fn (string $code): bool => $code !== '')));
    }

    /**
     * Company default per role: today's override from the settings JSONs, else today's code (existing companies,
     * legacy roles) or the profile default. Roles that already have a company mapping are left alone.
     */
    private function companyMappings(int $companyId, PurchasingProfile $profile, bool $existing): int
    {
        $mapped = AccountRoleMapping::query()->where('company_id', $companyId)->where('scope_type', MappingScope::Company)->pluck('role')->all();
        $added = 0;

        foreach (AccountRoles::all() as $role) {
            if (in_array($role->key, $mapped, true)) {
                continue;
            }

            $override = $this->legacyOverride($companyId, $role);
            $legacy = $existing && in_array($role->key, self::LEGACY_ROLES, true);
            $code = $override ?? ($legacy ? $role->defaultCode : $role->codeFor($profile));

            if ($code === null) {
                continue;
            }

            // Every role gets its default account, created (active) when the profile chart lacks it, e.g. 2115
            // drop-ship clearing on a Manufacturing company or 1160 WIP on a Retail one.
            $account = $this->ensureAccount($companyId, $code);

            if ($account === null || $account->is_header) {
                continue;
            }

            $this->map($companyId, $role->key, MappingScope::Company, 0, $account);
            $added++;
        }

        return $added;
    }

    /**
     * Today's company override of a role from inventory_settings or purchasing_settings default_accounts (role key or
     * an alias) or config variance_accounts: the first valid code that differs from today's default. Inventory
     * settings win over Purchasing settings; a different Purchasing override (e.g. grni, ppv) and any non-digit code
     * go to the legacy review list. Null when every source repeats the default.
     */
    public function legacyOverride(int $companyId, RoleDefinition $role): ?string
    {
        $keys = [$role->key, ...array_keys(array_filter(AccountRoles::ALIASES, fn (string $target): bool => $target === $role->key))];
        $candidates = [];

        foreach ($this->settingsJson($companyId) as $index => $json) {
            foreach ($keys as $key) {
                if (isset($json[$key])) {
                    $candidates[] = [self::SETTINGS_SOURCES[$index] ?? 'Settings', $json[$key]];
                }
            }
        }

        $configured = config("inventory.variance_accounts.{$role->key}");

        if (is_string($configured) && $configured !== '') {
            $candidates[] = ['config inventory.variance_accounts', $configured];
        }

        $override = null;
        $kept = '';

        foreach ($candidates as [$source, $code]) {
            if ($code === $role->defaultCode || $code === $override) {
                continue;
            }

            if (preg_match(GlAccount::CODE_PATTERN, $code) !== 1) {
                LegacyReview::record($companyId, LegacyReview::INVALID_CODE, MappingScope::Company, 0, $role->key, $code, $source);
            } elseif ($override === null) {
                $override = $code;
                $kept = "{$code} from {$source}";
            } else {
                LegacyReview::record($companyId, LegacyReview::CONFLICT, MappingScope::Company, 0, $role->key, $code, $source, $kept);
            }
        }

        return $override;
    }

    /** Category columns → item_category scope, for categories that have no mapping for the role yet. */
    private function categoryMappings(int $companyId): int
    {
        $added = 0;

        foreach (AccountRoles::all() as $role) {
            if ($role->categoryColumn === null || ! Schema::hasColumn('item_categories', $role->categoryColumn)) {
                continue;
            }

            $rows = DB::table('item_categories')->where('company_id', $companyId)->whereNotNull($role->categoryColumn)->get(['id', 'name', $role->categoryColumn]);

            foreach ($rows as $row) {
                $code = trim((string) ($row->{$role->categoryColumn} ?? ''));
                $account = $code === '' ? null : $this->ensureAccount($companyId, $code);

                if ($code !== '' && $account === null) {
                    LegacyReview::record($companyId, LegacyReview::INVALID_CODE, MappingScope::ItemCategory, (int) $row->id, $role->key, $code, 'Item category '.$row->name);
                }

                if ($account !== null && $this->mapIfMissing($companyId, $role->key, MappingScope::ItemCategory, (int) $row->id, $account)) {
                    $added++;
                }
            }
        }

        return $added;
    }

    /** reason_codes.gl_account → reason_code scope (scrap reasons map the loss role, others adjustment). */
    private function reasonMappings(int $companyId): int
    {
        if (! Schema::hasColumn('reason_codes', 'gl_account')) {
            return 0;
        }

        $added = 0;

        foreach (DB::table('reason_codes')->where('company_id', $companyId)->whereNotNull('gl_account')->get(['id', 'code', 'affects', 'gl_account']) as $row) {
            $code = trim((string) $row->gl_account);
            $account = $code === '' ? null : $this->ensureAccount($companyId, $code);

            if ($code !== '' && $account === null) {
                LegacyReview::record($companyId, LegacyReview::INVALID_CODE, MappingScope::ReasonCode, (int) $row->id, self::reasonRole((string) $row->affects), $code, 'Reason code '.$row->code);
            }

            if ($account !== null && $this->mapIfMissing($companyId, self::reasonRole((string) $row->affects), MappingScope::ReasonCode, (int) $row->id, $account)) {
                $added++;
            }
        }

        return $added;
    }

    /** Role a reason code overrides: scrap reasons the loss account, every other reason the adjustment account. */
    public static function reasonRole(string $affects): string
    {
        return $affects === ReasonAffects::Scrap->value ? 'loss' : 'adjustment';
    }

    private function mapIfMissing(int $companyId, string $role, MappingScope $scope, int $scopeId, GlAccount $account): bool
    {
        $exists = AccountRoleMapping::query()
            ->where('company_id', $companyId)
            ->where('role', $role)
            ->where('scope_type', $scope)
            ->where('scope_id', $scopeId)
            ->exists();

        if (! $exists) {
            $this->map($companyId, $role, $scope, $scopeId, $account);
        }

        return ! $exists;
    }

    private function map(int $companyId, string $role, MappingScope $scope, int $scopeId, GlAccount $account): void
    {
        AccountRoleMapping::query()->updateOrCreate(
            ['company_id' => $companyId, 'role' => $role, 'scope_type' => $scope, 'scope_id' => $scopeId],
            ['gl_account_id' => $account->id],
        );
    }

    /**
     * default_accounts of Inventory settings, then Purchasing settings, as role => code (blank values dropped).
     *
     * @return list<array<string, string>>
     */
    private function settingsJson(int $companyId): array
    {
        $result = [];

        foreach (['inventory_settings', 'purchasing_settings'] as $table) {
            if (! Schema::hasColumn($table, 'default_accounts')) {
                $result[] = [];

                continue;
            }

            $raw = DB::table($table)->where('company_id', $companyId)->value('default_accounts');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $json = [];

            foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
                if (is_string($key) && is_scalar($value) && trim((string) $value) !== '') {
                    $json[$key] = trim((string) $value);
                }
            }

            $result[] = $json;
        }

        return $result;
    }
}
