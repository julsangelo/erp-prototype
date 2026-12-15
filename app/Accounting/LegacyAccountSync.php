<?php

namespace App\Accounting;

use App\Accounting\Enums\MappingScope;
use App\Models\AccountRoleMapping;
use App\Models\GlAccount;
use App\Models\InventorySetting;
use App\Models\ItemCategory;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps account_role_mappings in step when code still writes the legacy sources (item category account columns,
 * reason_codes.gl_account, the default_accounts JSON of Inventory and Purchasing settings). Unknown codes are
 * imported as "Imported <code>" (needs review), as the code migration does. Reads always go through the mapping.
 */
class LegacyAccountSync
{
    public function __construct(
        private readonly ChartBootstrapper $bootstrapper,
        private readonly AccountMapper $mapper,
    ) {}

    public function category(ItemCategory $category): void
    {
        if (! Schema::hasColumn('item_categories', 'inventory_account')) {
            return;
        }

        foreach (AccountRoles::overridableBy(MappingScope::ItemCategory) as $role) {
            $column = $role->categoryColumn;

            if ($column === null || ! ($category->wasRecentlyCreated || $category->wasChanged($column))) {
                continue;
            }

            $this->apply($category->company_id, $role->key, MappingScope::ItemCategory, $category->id, $category->getAttribute($column), 'Item category '.$category->name);
        }
    }

    public function reason(ReasonCode $reason): void
    {
        if (! Schema::hasColumn('reason_codes', 'gl_account')) {
            return;
        }

        if (! ($reason->wasRecentlyCreated || $reason->wasChanged('gl_account') || $reason->wasChanged('affects'))) {
            return;
        }

        AccountRoleMapping::query()
            ->where('company_id', $reason->company_id)
            ->where('scope_type', MappingScope::ReasonCode)
            ->where('scope_id', $reason->id)
            ->delete();

        $this->apply($reason->company_id, ChartBootstrapper::reasonRole($reason->affects->value), MappingScope::ReasonCode, $reason->id, $reason->gl_account, 'Reason code '.$reason->code);
    }

    /**
     * A changed default_accounts key moves the company mapping; a key that only materialises today's default (the
     * inventory bootstrapper fills them in) leaves it alone, and a removed key falls back to the default code.
     */
    public function settings(InventorySetting|PurchasingSetting $settings): void
    {
        $table = $settings instanceof InventorySetting ? 'inventory_settings' : 'purchasing_settings';
        if (! Schema::hasColumn($table, 'default_accounts')) {
            return;
        }

        if (! ($settings->wasRecentlyCreated || $settings->wasChanged('default_accounts'))) {
            return;
        }

        $old = $settings->wasRecentlyCreated ? [] : $this->decode($settings->getOriginal('default_accounts'));
        $new = $this->decode($settings->default_accounts);

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $key) {
            if (! AccountRoles::exists($key)) {
                continue;
            }

            $role = AccountRoles::get($key);
            $before = $old[$key] ?? null;
            $after = $new[$key] ?? null;

            if ($before === $after || ($before === null && $after === $role->defaultCode)) {
                continue;
            }

            $this->apply($settings->company_id, $role->key, MappingScope::Company, 0, $after ?? $role->defaultCode, $settings instanceof InventorySetting ? 'Inventory settings' : 'Purchasing settings');
        }
    }

    private function apply(int $companyId, string $role, MappingScope $scope, int $scopeId, mixed $code, string $source): void
    {
        $code = is_scalar($code) ? trim((string) $code) : '';

        if ($code === '') {
            if ($scope !== MappingScope::Company) {
                $this->mapper->set($companyId, $role, $scope, $scopeId, null, check: false, mirror: false);
            }

            return;
        }

        $account = $this->bootstrapper->ensureAccount($companyId, $code);

        if ($account !== null) {
            $this->mapper->set($companyId, $role, $scope, $scopeId, $account, check: false, mirror: false);

            return;
        }

        // Not a chart code: the override is dropped (parents or the company default apply) and listed for review.
        if ($scope !== MappingScope::Company) {
            $this->mapper->set($companyId, $role, $scope, $scopeId, null, check: false, mirror: false);
        }

        LegacyReview::record($companyId, LegacyReview::INVALID_CODE, $scope, $scopeId, $role, $code, $source);
    }

    /** @return array<string, string> */
    private function decode(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        $result = [];

        foreach (is_array($value) ? $value : [] as $key => $code) {
            if (is_string($key) && is_scalar($code) && trim((string) $code) !== '') {
                $result[$key] = trim((string) $code);
            }
        }

        return $result;
    }

    /** Fills the account ids of a new journal line from its codes (null when a code is not in the chart). */
    public static function linkJournal(Model $entry): void
    {
        $companyId = $entry->getAttribute('company_id');
        $codes = array_filter([(string) $entry->getAttribute('debit_account'), (string) $entry->getAttribute('credit_account')]);

        if (! is_numeric($companyId) || $codes === []) {
            return;
        }

        $ids = GlAccount::query()->where('company_id', (int) $companyId)->whereIn('code', $codes)->pluck('id', 'code')->all();

        foreach (['debit', 'credit'] as $side) {
            if ($entry->getAttribute("{$side}_account_id") === null) {
                $entry->setAttribute("{$side}_account_id", $ids[(string) $entry->getAttribute("{$side}_account")] ?? null);
            }
        }
    }
}
