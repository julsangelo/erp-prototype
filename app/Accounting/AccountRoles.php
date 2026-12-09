<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\MappingScope;
use InvalidArgumentException;

/**
 * The one source of truth for system account roles: accepted account types, default codes and override scopes.
 *
 * Merged duplicates: `ppv` (AccountRole enum, purchasing and variance accounts) is one role; the enum's `freight`
 * and purchasing's `accrued_import` are aliases of `accrued_landed_cost`.
 *
 * Resolution order (ChartResolver): reason code (adjustment, loss) → item category → parent categories →
 * warehouse (inventory, when accounts per warehouse is on) → company default.
 */
final class AccountRoles
{
    /** Old role keys that still resolve. */
    public const array ALIASES = [
        'freight' => 'accrued_landed_cost',
        'accrued_import' => 'accrued_landed_cost',
    ];

    /** @var array<string, RoleDefinition>|null */
    private static ?array $definitions = null;

    /** @return array<string, RoleDefinition> role key => definition, in display order */
    public static function all(): array
    {
        return self::$definitions ??= self::build();
    }

    public static function exists(string $role): bool
    {
        return array_key_exists(self::ALIASES[$role] ?? $role, self::all());
    }

    /** Canonical key of a role or alias; throws for unknown roles. */
    public static function canonical(string $role): string
    {
        $key = self::ALIASES[$role] ?? $role;

        if (! array_key_exists($key, self::all())) {
            throw new InvalidArgumentException("Unknown account role [{$role}].");
        }

        return $key;
    }

    public static function get(string $role): RoleDefinition
    {
        return self::all()[self::canonical($role)];
    }

    /**
     * Roles a scope can override, e.g. the item category roles.
     *
     * @return list<RoleDefinition>
     */
    public static function overridableBy(MappingScope $scope): array
    {
        return array_values(array_filter(self::all(), fn (RoleDefinition $role): bool => $role->overridableBy($scope)));
    }

    /** Role whose override lives in an item_categories column. */
    public static function forCategoryColumn(string $column): ?RoleDefinition
    {
        foreach (self::all() as $role) {
            if ($role->categoryColumn === $column) {
                return $role;
            }
        }

        return null;
    }

    /** @return array<string, RoleDefinition> */
    private static function build(): array
    {
        $asset = [AccountType::Asset];
        $liability = [AccountType::Liability];
        $equity = [AccountType::Equity];
        $income = [AccountType::Income];
        $cost = [AccountType::CostOfSales];
        $costOrExpense = [AccountType::CostOfSales, AccountType::Expense];
        $expense = [AccountType::Expense];
        $category = MappingScope::ItemCategory;
        $reason = MappingScope::ReasonCode;
        $warehouse = MappingScope::Warehouse;
        $merch = ['retail' => '1170', 'distribution' => '1170'];

        $roles = [
            // Inventory
            new RoleDefinition('inventory', 'Inventory', 'Inventory', $asset, '1150', $merch, [$category, $warehouse], 'inventory_account'),
            new RoleDefinition('cogs', 'Inventory', 'Cost of goods sold', $cost, '5100', [], [$category], 'cogs_account'),
            new RoleDefinition('grni', 'Inventory', 'Goods received not invoiced', $liability, '2110', [], [$category], 'grni_account'),
            new RoleDefinition('adjustment', 'Inventory', 'Inventory adjustment', $costOrExpense, '5190', [], [$reason, $category], 'adjustment_account'),
            new RoleDefinition('loss', 'Inventory', 'Inventory loss / scrap', $costOrExpense, '5191', [], [$reason, $category], 'loss_account'),
            new RoleDefinition('wip', 'Inventory', 'Work in process', $asset, '1160', [], [$category], 'wip_account'),
            new RoleDefinition('opening_balance', 'Inventory', 'Opening balance equity', $equity, '3900'),
            new RoleDefinition('write_down', 'Inventory', 'Inventory write-down', $cost, '5195'),
            new RoleDefinition('write_down_allowance', 'Inventory', 'Allowance for inventory write-down', $asset, '1149'),
            new RoleDefinition('dropship_clearing', 'Inventory', 'Drop-ship clearing', $liability, '2115'),
            // Costing
            new RoleDefinition('ppv', 'Costing', 'Purchase price variance', $cost, '5180', mergedFrom: 'was in 3 places'),
            new RoleDefinition('material_usage', 'Costing', 'Material usage variance', $cost, '5181'),
            new RoleDefinition('yield_scrap', 'Costing', 'Yield / scrap variance', $cost, '5182'),
            new RoleDefinition('labour_efficiency', 'Costing', 'Labour efficiency variance', $cost, '5183'),
            new RoleDefinition('overhead', 'Costing', 'Overhead variance', $cost, '5184'),
            new RoleDefinition('production_variance', 'Costing', 'Production variance', $cost, '5185'),
            new RoleDefinition('standard_revaluation', 'Costing', 'Standard cost revaluation', $cost, '5189'),
            new RoleDefinition('applied_labour', 'Costing', 'Applied labour', $cost, '5300'),
            new RoleDefinition('applied_overhead', 'Costing', 'Applied overhead', $cost, '5310'),
            // Purchasing
            new RoleDefinition('ap', 'Purchasing', 'Accounts payable', $liability, '2100'),
            new RoleDefinition('input_vat', 'Purchasing', 'Input VAT', $asset, '1410'),
            new RoleDefinition('ewt_payable', 'Purchasing', 'EWT payable', $liability, '2160'),
            new RoleDefinition('asset_clearing', 'Purchasing', 'Asset clearing', $asset, '1590'),
            new RoleDefinition('accrued_landed_cost', 'Purchasing', 'Accrued freight / import costs', $liability, '2120', mergedFrom: 'was freight + accrued_import'),
            // Payables, banking
            new RoleDefinition('cash_on_hand', 'Payables', 'Cash on hand', $asset, '1000'),
            new RoleDefinition('supplier_advances', 'Payables', 'Advances to suppliers', $asset, '1430'),
            new RoleDefinition('bank_charges', 'Payables', 'Bank charges', $expense, '6300'),
            new RoleDefinition('fx_gain', 'Payables', 'Foreign exchange gain', $income, '4120'),
            new RoleDefinition('fx_loss', 'Payables', 'Foreign exchange loss', $expense, '6120'),
            // Sales (later)
            new RoleDefinition('ar', 'Sales', 'Accounts receivable', $asset, '1100'),
            new RoleDefinition('sales', 'Sales', 'Sales', $income, '4000', [], [$category]),
            new RoleDefinition('sales_returns', 'Sales', 'Sales returns', $income, '4010'),
            new RoleDefinition('sales_discounts', 'Sales', 'Sales discounts', $income, '4020'),
            new RoleDefinition('output_vat', 'Sales', 'Output VAT', $liability, '2150'),
            new RoleDefinition('deferred_output_vat', 'Sales', 'Deferred output VAT', $liability, '2155'),
            new RoleDefinition('cwt_receivable', 'Sales', 'Creditable withholding tax', $asset, '1120'),
            new RoleDefinition('customer_deposits', 'Sales', 'Customer deposits', $liability, '2130'),
            new RoleDefinition('bad_debts', 'Sales', 'Bad debts', $expense, '6200'),
            new RoleDefinition('doubtful_allowance', 'Sales', 'Allowance for doubtful accounts', $asset, '1105'),
            new RoleDefinition('freight_out', 'Sales', 'Freight-out', $expense, '6400', ['services' => null]),
            // Assets, close
            new RoleDefinition('disposal_gain', 'Assets', 'Gain on disposal', $income, '4110'),
            new RoleDefinition('disposal_loss', 'Assets', 'Loss on disposal', $expense, '6110'),
            new RoleDefinition('retained_earnings', 'Assets', 'Retained earnings', $equity, '3100'),
        ];

        $definitions = [];

        foreach ($roles as $role) {
            $definitions[$role->key] = $role;
        }

        return $definitions;
    }
}
