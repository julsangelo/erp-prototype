<?php

namespace App\Accounting;

use App\Accounting\Enums\MappingScope;
use App\Models\AccountingSetting;
use App\Models\AccountRoleMapping;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Location;
use App\Models\StockBalance;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The one chart-of-accounts resolver: role → account through account_role_mappings.
 *
 * Order: reason code (adjustment, loss) → item category → parent categories → warehouse (inventory, only when
 * accounts per warehouse is on) → company default. Category wins over warehouse; there are no combined overrides.
 * A role with no account blocks posting.
 */
class ChartResolver
{
    /** @var array<int, true> companies whose chart is known to exist */
    private array $ensured = [];

    public function __construct(private readonly ChartBootstrapper $bootstrapper) {}

    /** The account, or AccountingException "No account is mapped to <role>…". */
    public function resolve(string $role, ?ItemCategory $category = null, ?int $reasonCodeId = null, ?int $warehouseId = null): ResolvedAccount
    {
        return $this->find($role, $category, $reasonCodeId, $warehouseId)
            ?? throw AccountingException::unmapped(AccountRoles::get($role));
    }

    public function code(string $role, ?ItemCategory $category = null, ?int $reasonCodeId = null, ?int $warehouseId = null): string
    {
        return $this->resolve($role, $category, $reasonCodeId, $warehouseId)->code();
    }

    public function find(string $role, ?ItemCategory $category = null, ?int $reasonCodeId = null, ?int $warehouseId = null): ?ResolvedAccount
    {
        $definition = AccountRoles::get($role);
        $companyId = $this->companyId();
        /** @var array<string, AccountRoleMapping> $mappings */
        $mappings = AccountRoleMapping::query()
            ->with('account')
            ->where('company_id', $companyId)
            ->where('role', $definition->key)
            ->get()
            ->keyBy(fn (AccountRoleMapping $mapping): string => $mapping->scope_type->value.'#'.$mapping->scope_id)
            ->all();
        $pick = fn (MappingScope $scope, int $id): ?GlAccount => ($mappings[$scope->value.'#'.$id] ?? null)?->account;

        if ($reasonCodeId !== null && $definition->overridableBy(MappingScope::ReasonCode) && ($account = $pick(MappingScope::ReasonCode, $reasonCodeId)) !== null) {
            return new ResolvedAccount($account, 'reason', $reasonCodeId);
        }

        if ($definition->overridableBy(MappingScope::ItemCategory)) {
            $source = 'category';
            $seen = [];

            while ($category !== null && ! in_array($category->id, $seen, true)) {
                if (($account = $pick(MappingScope::ItemCategory, $category->id)) !== null) {
                    return new ResolvedAccount($account, $source, $category->id);
                }

                $seen[] = $category->id;
                $source = 'parent';
                $category = $category->parent_id === null ? null : ItemCategory::query()->find($category->parent_id);
            }
        }

        if ($warehouseId !== null && $definition->overridableBy(MappingScope::Warehouse) && $this->perWarehouse()
            && ($account = $pick(MappingScope::Warehouse, $warehouseId)) !== null) {
            return new ResolvedAccount($account, 'warehouse', $warehouseId);
        }

        $account = $pick(MappingScope::Company, 0);

        return $account === null ? null : new ResolvedAccount($account, 'company');
    }

    /** Company default account of a role, or null when unmapped. */
    public function companyAccount(string $role): ?GlAccount
    {
        return $this->find($role)?->account;
    }

    /**
     * Codes mapped to the roles in any scope (company and every override), e.g. every inventory and WIP account.
     *
     * @param  list<string>  $roles
     * @return list<string>
     */
    public function mappedCodes(array $roles): array
    {
        $roles = array_map(fn (string $role): string => AccountRoles::canonical($role), $roles);

        return array_values(GlAccount::query()
            ->whereIn('id', AccountRoleMapping::query()->where('company_id', $this->companyId())->whereIn('role', $roles)->select('gl_account_id'))
            ->orderBy('code')
            ->pluck('code')
            ->map(fn ($code): string => (string) $code)
            ->unique()
            ->all());
    }

    /** The item's inventory account for a warehouse (the warehouse counts only while per-warehouse accounts are on). */
    public function inventoryCode(Item $item, ?int $warehouseId): string
    {
        return $this->code('inventory', $this->categoryOf($item), null, $warehouseId);
    }

    /**
     * Splits an inventory amount of an item over the inventory accounts of the warehouses holding its stock, in
     * proportion to the quantity on hand there. One account when per-warehouse accounts are off or every warehouse
     * maps to the same account; the last account takes the rounding so the parts add up to the amount.
     *
     * @param  iterable<StockBalance>  $balances
     * @return non-empty-list<array{0: string, 1: BigDecimal}> [code, amount] pairs
     */
    public function inventorySplit(Item $item, BigDecimal $amount, iterable $balances): array
    {
        $category = $this->categoryOf($item);
        $default = $this->code('inventory', $category);

        if (! $this->perWarehouse()) {
            return [[$default, $amount]];
        }

        $byLocation = [];

        foreach ($balances as $balance) {
            $byLocation[$balance->location_id] = ($byLocation[$balance->location_id] ?? BigDecimal::zero())->plus($balance->qty_on_hand);
        }

        $warehouses = Location::query()->whereIn('id', array_keys($byLocation))->pluck('warehouse_id', 'id');
        $byCode = [];

        foreach ($byLocation as $locationId => $qty) {
            if (! $qty->isPositive()) {
                continue;
            }

            $warehouseId = $warehouses->get($locationId);
            // Keyed with a prefix: digit-only codes would become integer keys.
            $code = 'c'.$this->code('inventory', $category, null, $warehouseId === null ? null : (int) $warehouseId);
            $byCode[$code] = ($byCode[$code] ?? BigDecimal::zero())->plus($qty);
        }

        if (count($byCode) <= 1) {
            $only = array_key_first($byCode);

            return [[$only === null ? $default : substr((string) $only, 1), $amount]];
        }

        $total = array_reduce($byCode, fn (BigDecimal $sum, BigDecimal $qty): BigDecimal => $sum->plus($qty), BigDecimal::zero());
        $last = array_key_last($byCode);
        $left = $amount;
        $parts = [];

        foreach ($byCode as $code => $qty) {
            $share = $code === $last ? $left : $amount->multipliedBy($qty)->dividedBy($total, 4, RoundingMode::HalfUp);
            $parts[] = [substr((string) $code, 1), $share];
            $left = $left->minus($share);
        }

        return $parts;
    }

    private function categoryOf(Item $item): ?ItemCategory
    {
        return $item->category_id === null ? null : ($item->category ?? ItemCategory::query()->find($item->category_id));
    }

    public function accountByCode(string $code): ?GlAccount
    {
        return GlAccount::query()->where('company_id', $this->companyId())->where('code', $code)->first();
    }

    public function perWarehouse(): bool
    {
        return AccountingSetting::forCompany($this->companyId())->per_warehouse_accounts;
    }

    /** Current company, with its chart seeded on first use when it has none (a company created after the module). */
    public function companyId(): int
    {
        $company = Company::current();

        if (! isset($this->ensured[$company->id])) {
            $this->bootstrapper->ensureForCompany($company);
            $this->ensured[$company->id] = true;
        }

        return $company->id;
    }
}
