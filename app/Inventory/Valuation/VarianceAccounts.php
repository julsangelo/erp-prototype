<?php

namespace App\Inventory\Valuation;

use App\Models\InventorySetting;

/**
 * Standard costing accounts (PPV 5180, production variances 5181–5185, standard cost revaluation 5189).
 * Company settings (inventory_settings.default_accounts) override config('inventory.variance_accounts').
 */
class VarianceAccounts
{
    public const string PPV = 'ppv';

    public const string MATERIAL_USAGE = 'material_usage';

    public const string YIELD_SCRAP = 'yield_scrap';

    public const string LABOUR_EFFICIENCY = 'labour_efficiency';

    public const string OVERHEAD = 'overhead';

    public const string PRODUCTION_VARIANCE = 'production_variance';

    public const string STANDARD_REVALUATION = 'standard_revaluation';

    private const array DEFAULTS = [
        self::PPV => '5180',
        self::MATERIAL_USAGE => '5181',
        self::YIELD_SCRAP => '5182',
        self::LABOUR_EFFICIENCY => '5183',
        self::OVERHEAD => '5184',
        self::PRODUCTION_VARIANCE => '5185',
        self::STANDARD_REVALUATION => '5189',
    ];

    public static function code(string $key): string
    {
        $stored = InventorySetting::current()->default_accounts ?? [];
        $value = $stored[$key] ?? null;

        if (is_string($value) && $value !== '') {
            return $value;
        }

        $configured = config("inventory.variance_accounts.{$key}");

        return is_string($configured) && $configured !== '' ? $configured : (self::DEFAULTS[$key] ?? '5185');
    }

    /** Display name of an account code from config('inventory.accounts'), or '' when unknown. */
    public static function name(string $code): string
    {
        $name = config("inventory.accounts.{$code}");

        return is_string($name) ? $name : '';
    }
}
