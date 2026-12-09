<?php

namespace App\Inventory\Valuation;

use App\Accounting\AccountRoles;
use App\Accounting\ChartResolver;

/**
 * Standard costing accounts (PPV 5180, production variances 5181–5185, standard cost revaluation 5189), read from
 * the chart of accounts mapping. config('inventory.variance_accounts') and inventory_settings.default_accounts are
 * legacy seed sources only. `ppv` is the same role as Purchasing's and the inventory enum's.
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

    public static function code(string $key): string
    {
        return app(ChartResolver::class)->code(AccountRoles::exists($key) ? $key : self::PRODUCTION_VARIANCE);
    }

    /** Display name of an account code from the chart of accounts, or '' when the code is not in it. */
    public static function name(string $code): string
    {
        return app(ChartResolver::class)->accountByCode($code)->name ?? '';
    }
}
